<?php
declare(strict_types=1);

final class HrAlertQueue
{
    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function migrate()
    {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS hr_alert_cron_state (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            started_from INTEGER NOT NULL,
            last_started INTEGER NOT NULL,
            last_finished INTEGER,
            greetings_through INTEGER,
            error TEXT
        )");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS hr_alert_cron_cursors (
            alert_id INTEGER PRIMARY KEY,
            checked_through INTEGER NOT NULL
        )");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS hr_alert_deliveries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            alert_id INTEGER NOT NULL,
            scheduled_at INTEGER NOT NULL,
            scheduled_day TEXT NOT NULL,
            user_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            retry_at INTEGER NOT NULL,
            delivery_key TEXT NOT NULL UNIQUE,
            context TEXT
        )");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_hr_alert_delivery_due
            ON hr_alert_deliveries (status, retry_at, scheduled_at)");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS hr_alert_delivery_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            delivery_id INTEGER NOT NULL REFERENCES hr_alert_deliveries(id),
            started_at INTEGER NOT NULL,
            finished_at INTEGER,
            status TEXT NOT NULL,
            error TEXT
        )");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_hr_alert_attempt_delivery
            ON hr_alert_delivery_attempts (delivery_id, id)");
    }

    public static function localTime(int $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('Europe/Lisbon'));
    }

    public function start(int $now)
    {
        $start = $this->pdo->prepare('INSERT OR IGNORE INTO hr_alert_cron_state
            (id, started_from, last_started) VALUES (1, ?, ?)');
        $start->execute([self::localTime($now)->setTime(0, 0)->getTimestamp() - 1, $now]);
        $this->pdo->prepare('UPDATE hr_alert_cron_state SET last_started = ? WHERE id = 1')->execute([$now]);

        // Only a runner holding the lock can reach here. Any unfinished SMTP attempt
        // belongs to a stopped process and may already have reached the server.
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("UPDATE hr_alert_delivery_attempts SET status = 'uncertain',
                finished_at = ?, error = 'Execução interrompida durante o envio. Confirme a entrega no servidor SMTP.'
                WHERE status = 'sending'")->execute([$now]);
            $this->pdo->exec("UPDATE hr_alert_deliveries SET status = 'uncertain' WHERE status = 'sending'");
            $this->pdo->prepare("UPDATE hr_alert_delivery_attempts SET status = 'pending', finished_at = ?,
                error = 'Execução interrompida antes da aceitação SMTP.' WHERE status = 'preparing'")->execute([$now]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function finish(int $now, string $error = '')
    {
        $this->pdo->prepare('UPDATE hr_alert_cron_state SET last_finished = ?, error = ? WHERE id = 1')
            ->execute([$now, $error]);
    }

    public static function dueDates(array $alert, int $after, int $through): array
    {
        if ($after >= $through || !preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', trim($alert['send_time']), $parts)) {
            return [];
        }

        $dates = [];
        for ($day = self::localTime($after)->setTime(0, 0); $day->getTimestamp() <= $through; $day = $day->modify('+1 day')) {
            $monthlyDay = min(max(1, (int) $alert['monthly_day']), (int) $day->format('t'));
            $scheduled = $alert['schedule_frequency'] === 'monthly'
                ? (int) $day->format('j') === $monthlyDay
                : in_array($day->format('N'), array_map('trim', explode(',', $alert['weekdays_mask'])), true);

            if ($scheduled) {
                $due = $day->setTime((int) $parts[1], (int) $parts[2]);
                if ($due->getTimestamp() > $after && $due->getTimestamp() <= $through) {
                    $dates[] = $due;
                }
            }
        }
        return $dates;
    }

    public function enqueue(int $now, callable $recipients): array
    {
        $errors = [];
        $this->pdo->beginTransaction();
        try {
            $alerts = $this->pdo->query('SELECT a.*, c.checked_through, s.started_from
                FROM hr_alerts a CROSS JOIN hr_alert_cron_state s
                LEFT JOIN hr_alert_cron_cursors c ON c.alert_id = a.id WHERE a.is_active = 1 AND s.id = 1')
                ->fetchAll();
            $insert = $this->pdo->prepare('INSERT OR IGNORE INTO hr_alert_deliveries
                (alert_id, scheduled_at, scheduled_day, user_id, retry_at, delivery_key) VALUES (?, ?, ?, ?, ?, ?)');
            $advance = $this->pdo->prepare('INSERT OR REPLACE INTO hr_alert_cron_cursors
                (alert_id, checked_through) VALUES (?, ?)');
            foreach ($alerts as $alert) {
                $alertId = (int) $alert['id'];
                $created = new DateTimeImmutable($alert['created_at'] ?: 'now', new DateTimeZone('UTC'));
                $after = max((int) $alert['started_from'], (int) $alert['checked_through'], (int) $alert['schedule_start_at'],
                    $created->getTimestamp() - 1);
                $dates = self::dueDates($alert, $after, $now);
                if ($alert['checked_through'] === null && $alert['last_sent_at']) {
                    $lastSentDay = substr($alert['last_sent_at'], 0, 10);
                    $dates = array_filter($dates, static function (DateTimeImmutable $date) use ($lastSentDay): bool {
                        return $date->format('Y-m-d') > $lastSentDay;
                    });
                }

                if ($dates) {
                    $users = $recipients($alert);
                    if (!$users) {
                        $errors[] = 'Alerta #' . $alertId . ' sem destinatários elegíveis.';
                        continue;
                    }
                    foreach ($dates as $date) {
                        foreach ($users as $user) {
                            $day = $date->format('Y-m-d');
                            $userId = (int) $user['id'];
                            $key = 'alert:' . $alertId . ':' . $day . ':' . $userId;
                            $insert->execute([$alertId, $date->getTimestamp(), $day, $userId, $date->getTimestamp(), $key]);
                        }
                    }
                }
                $advance->execute([$alertId, max($now, $after)]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
        return $errors;
    }

    public function enqueueAutomatic(string $key, DateTimeImmutable $date, int $userId, array $context)
    {
        $this->pdo->prepare('INSERT OR IGNORE INTO hr_alert_deliveries
            (alert_id, scheduled_at, scheduled_day, user_id, retry_at, delivery_key, context) VALUES (0, ?, ?, ?, ?, ?, ?)')
            ->execute([$date->getTimestamp(), $date->format('Y-m-d'), $userId, $date->getTimestamp(),
                $key, json_encode($context)]);
    }

    public function greetingStart(): DateTimeImmutable
    {
        $timestamp = (int) $this->pdo->query('SELECT COALESCE(greetings_through, started_from + 1)
            FROM hr_alert_cron_state WHERE id = 1')->fetchColumn();
        return self::localTime($timestamp)->setTime(0, 0);
    }

    public function markGreetingsChecked(int $now)
    {
        $this->pdo->prepare('UPDATE hr_alert_cron_state SET greetings_through = ? WHERE id = 1')->execute([$now]);
    }

    public function process(int $now, callable $prepare, callable $send): int
    {
        $due = $this->pdo->prepare("SELECT * FROM hr_alert_deliveries
            WHERE status = 'pending' AND retry_at <= ? ORDER BY scheduled_at, id");
        $due->execute([$now]);
        $sent = 0;
        foreach ($due->fetchAll() as $item) {
            try {
                $mail = $prepare($item);
            } catch (Throwable $exception) {
                $this->record($item, 'preparing');
                $this->record($item, 'pending', 'Falha ao preparar o e-mail. Consulte o log PHP.');
                error_log('Cron Alertas RH, entrega #' . $item['id'] . ': ' . $exception->getMessage());
                continue;
            }

            $this->record($item, 'preparing');
            if ($mail === null) {
                $this->record($item, 'cancelled', 'Alerta inativo ou destinatário deixou de ser elegível.');
                continue;
            }

            $result = $send($mail, 'gestisser-rh-' . $item['id'], function () use ($item) {
                $this->record($item, 'sending');
            });
            if ($result['sent']) {
                $this->record($item, 'sent', '', $mail);
                $sent++;
                continue;
            }

            $uncertain = !empty($result['uncertain']);
            $error = $uncertain
                ? 'Confirmação SMTP em falta. Verifique a entrega antes de repetir.'
                : 'Envio SMTP falhou. Consulte o log PHP.';
            $this->record($item, $uncertain ? 'uncertain' : 'pending', $error);
            error_log('Cron Alertas RH, entrega #' . $item['id'] . ': ' . $result['error']);
        }
        return $sent;
    }

    private function record(array $item, string $status, string $error = '', array $mail = [])
    {
        $now = time();
        $id = (int) $item['id'];
        $this->pdo->beginTransaction();
        try {
            if ($status === 'preparing') {
                $this->pdo->prepare("INSERT INTO hr_alert_delivery_attempts
                    (delivery_id, started_at, status) VALUES (?, ?, 'preparing')")->execute([$id, $now]);
                $this->pdo->commit();
                return;
            }
            if ($status === 'sending') {
                $this->pdo->prepare("UPDATE hr_alert_delivery_attempts SET status = 'sending'
                    WHERE delivery_id = ? AND status = 'preparing'")->execute([$id]);
            } else {
                $this->pdo->prepare("UPDATE hr_alert_delivery_attempts SET status = ?, finished_at = ?, error = ?
                    WHERE delivery_id = ? AND status IN ('preparing', 'sending')")->execute([$status, $now, $error, $id]);
            }
            $this->pdo->prepare('UPDATE hr_alert_deliveries SET status = ?, retry_at = ? WHERE id = ?')
                ->execute([$status, $status === 'pending' ? $now + 300 : $now, $id]);
            if ($status === 'sent' && (int) $item['alert_id'] > 0) {
                $this->pdo->prepare('UPDATE hr_alerts SET last_sent_at = ? WHERE id = ?')
                    ->execute([self::localTime($now)->format('Y-m-d H:i:s'), (int) $item['alert_id']]);
            }
            if ($status === 'sent' && isset($mail['greeting'])) {
                $this->pdo->prepare('INSERT OR IGNORE INTO hr_greeting_email_log
                    (user_id, greeting_type, event_date, greeting_image_id, recipient_email) VALUES (?, ?, ?, ?, ?)')
                    ->execute([(int) $item['user_id'], $mail['greeting'], $item['scheduled_day'], $mail['image_id'], $mail['email']]);
            }
            if ($status === 'sent' && isset($mail['employee_id'])) {
                $this->pdo->prepare('INSERT OR IGNORE INTO hr_citizen_card_expiry_email_log
                    (user_id, expiry_date, recipient_email) VALUES (?, ?, ?)')
                    ->execute([$mail['employee_id'], $mail['expiry'], $mail['email']]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function status(): array
    {
        if (!$this->pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'hr_alert_delivery_attempts'")->fetchColumn()) {
            return ['state' => [], 'pending' => 0, 'uncertain' => 0, 'errors' => []];
        }

        $counts = $this->pdo->query("SELECT status, COUNT(*) AS total FROM hr_alert_deliveries
            WHERE status IN ('pending', 'sending', 'uncertain') GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
        $errors = $this->pdo->query("SELECT d.id, a.error FROM hr_alert_deliveries d
            JOIN hr_alert_delivery_attempts a ON a.id = (SELECT MAX(id) FROM hr_alert_delivery_attempts WHERE delivery_id = d.id)
            WHERE d.status IN ('pending', 'uncertain') AND a.error <> '' ORDER BY a.id DESC LIMIT 10")->fetchAll();
        return [
            'state' => $this->pdo->query('SELECT * FROM hr_alert_cron_state WHERE id = 1')->fetch() ?: [],
            'pending' => (int) ($counts['pending'] ?? 0) + (int) ($counts['sending'] ?? 0),
            'uncertain' => (int) ($counts['uncertain'] ?? 0),
            'errors' => $errors,
        ];
    }
}
