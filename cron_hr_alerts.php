<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('GESTISSER_SESSIONLESS', true);
require_once __DIR__ . '/bootstrap/config.php';

if (!app_config('cron_enabled', false) || !app_config('external_services_enabled', false)) {
    exit(0);
}

$storage = (string) app_config('paths.storage');
if (!is_dir($storage)) {
    @mkdir($storage, 0750, true);
}
$lock = @fopen($storage . '/hr-alerts-cron.lock', 'c');
if ($lock === false) {
    fwrite(STDERR, "Não foi possível abrir o bloqueio do Cron de Alertas RH.\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
    fclose($lock);
    if ($wouldBlock) {
        exit(0);
    }
    fwrite(STDERR, "Não foi possível obter o bloqueio do Cron de Alertas RH.\n");
    exit(1);
}

function parse_selected_user_ids(string $raw): array
{
    if (trim($raw) === '') {
        return [];
    }

    $ids = array_map('intval', array_map('trim', explode(',', $raw)));
    $ids = array_values(array_filter($ids, static function (int $id): bool { return $id > 0; }));

    return array_values(array_unique($ids));
}

function fetch_alert_recipient_users(PDO $pdo, array $selectedUserIds): array
{
    $baseSql = 'SELECT id, name, email AS professional_email, COALESCE(NULLIF(TRIM(personal_email), ""), email) AS email, user_number, department
                FROM users
                WHERE is_active = 1
                  AND email_notifications_active = 1
                  AND TRIM(COALESCE(NULLIF(personal_email, ""), email)) <> ""';

    $params = [];
    if ($selectedUserIds !== []) {
        $placeholders = implode(',', array_fill(0, count($selectedUserIds), '?'));
        $baseSql .= ' AND id IN (' . $placeholders . ')';
        $params = $selectedUserIds;
    }

    $sqlWithCollation = $baseSql . ' ORDER BY name COLLATE NOCASE ASC';
    $sqlFallback = $baseSql . ' ORDER BY name ASC';

    try {
        $stmt = $pdo->prepare($sqlWithCollation);
        $stmt->execute($params);
    } catch (Throwable $exception) {
        $stmt = $pdo->prepare($sqlFallback);
        $stmt->execute($params);
    }

    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return is_array($users) ? $users : [];
}

function build_absences_daily_body(PDO $pdo, array $alert, DateTimeImmutable $now): string
{
    $today = $now->format('Y-m-d');

    $body = 'Alerta RH: ' . (string) ($alert['name'] ?? 'Sem nome') . PHP_EOL;
    $body .= 'Data/Hora: ' . $now->format('d/m/Y H:i') . PHP_EOL . PHP_EOL;

    $absStmt = $pdo->prepare(
        'SELECT u.name, v.start_date, v.end_date, v.status
         FROM hr_vacation_events v
         INNER JOIN users u ON u.id = v.user_id
         WHERE ? BETWEEN v.start_date AND v.end_date
         ORDER BY u.name COLLATE NOCASE ASC'
    );
    $absStmt->execute([$today]);

    $rows = $absStmt->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($rows) || count($rows) === 0) {
        $body .= 'Sem ausências previstas para hoje (' . $today . ').' . PHP_EOL;
        return $body;
    }

    $body .= 'Ausências previstas para hoje:' . PHP_EOL;
    foreach ($rows as $row) {
        $body .= '- '
            . (string) ($row['name'] ?? 'Sem nome')
            . ' (' . (string) ($row['start_date'] ?? '')
            . ' a ' . (string) ($row['end_date'] ?? '')
            . ', ' . (string) ($row['status'] ?? '') . ')'
            . PHP_EOL;
    }

    return $body;
}

function build_generic_alert_body(array $alert, DateTimeImmutable $now): string
{
    $body = 'Alerta RH: ' . (string) ($alert['name'] ?? 'Sem nome') . PHP_EOL;
    $body .= 'Data/Hora: ' . $now->format('d/m/Y H:i') . PHP_EOL . PHP_EOL;
    $body .= 'Tipo de alerta: ' . (string) ($alert['alert_type'] ?? 'desconhecido') . PHP_EOL;

    return $body;
}

function fetch_active_greeting_images(PDO $pdo, string $type): array
{
    $stmt = $pdo->prepare('SELECT id, title, file_path, original_name, mime_type FROM hr_greeting_images WHERE greeting_type = ? AND is_active = 1 ORDER BY sort_order ASC, id ASC');
    $stmt->execute([$type]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function hr_greeting_types(): array
{
    return [
        'birthday' => ['column' => 'birth_date', 'subject' => 'Parabéns pelo seu aniversário!',
            'body' => 'Muitos parabéns, {name}! A equipa deseja-lhe um excelente dia.'],
        'work_anniversary' => ['column' => 'hire_date', 'subject' => 'Parabéns pelo aniversário de empresa!',
            'body' => 'Parabéns, {name}! Obrigado por mais um ano connosco.'],
    ];
}

function enqueue_hr_greetings(PDO $pdo, HrAlertQueue $queue, DateTimeImmutable $now)
{
    foreach (hr_greeting_types() as $type => $config) {
        if (!fetch_active_greeting_images($pdo, $type)) {
            continue;
        }
        $stmt = $pdo->prepare('SELECT id FROM users
            WHERE is_active = 1 AND email_notifications_active = 1
              AND TRIM(COALESCE(NULLIF(TRIM(personal_email), ""), email)) <> ""
              AND substr(' . $config['column'] . ', 6, 5) = ?
              AND NOT EXISTS (SELECT 1 FROM hr_greeting_email_log l
                WHERE l.user_id = users.id AND l.greeting_type = ? AND l.event_date = ?)');
        for ($day = $queue->greetingStart(); $day <= $now; $day = $day->modify('+1 day')) {
            $dayKey = $day->format('Y-m-d');
            $stmt->execute([$day->format('m-d'), $type, $dayKey]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $userId) {
                $queue->enqueueAutomatic($type . ':' . $dayKey . ':' . $userId, $day, (int) $userId, ['greeting' => $type]);
            }
        }
    }
    $queue->markGreetingsChecked($now->getTimestamp());
}

function enqueue_expired_citizen_cards(PDO $pdo, HrAlertQueue $queue, DateTimeImmutable $now)
{
    $stmt = $pdo->prepare('SELECT employee.id AS employee_id, employee.citizen_card_expiry_date AS expiry,
            recipient.id AS user_id, TRIM(recipient.email) AS email
        FROM users employee CROSS JOIN users recipient
        WHERE employee.is_active = 1 AND TRIM(COALESCE(employee.citizen_card_expiry_date, "")) <> ""
          AND employee.citizen_card_expiry_date <= ?
          AND recipient.is_active = 1 AND recipient.email_notifications_active = 1
          AND (recipient.is_admin = 1 OR recipient.access_profile = "RH") AND TRIM(COALESCE(recipient.email, "")) <> ""
          AND NOT EXISTS (SELECT 1 FROM hr_citizen_card_expiry_email_log l
             WHERE l.user_id = employee.id AND l.expiry_date = employee.citizen_card_expiry_date AND l.recipient_email = TRIM(recipient.email))');
    $stmt->execute([$now->format('Y-m-d')]);
    foreach ($stmt->fetchAll() as $row) {
        $key = 'card:' . $row['employee_id'] . ':' . $row['expiry'] . ':' . $row['email'];
        $queue->enqueueAutomatic($key, $now, (int) $row['user_id'], [
            'employee_id' => (int) $row['employee_id'], 'expiry' => $row['expiry'], 'email' => $row['email'],
        ]);
    }
}

function prepare_automatic_hr_alert(PDO $pdo, array $item)
{
    $context = json_decode((string) $item['context'], true);
    $userId = (int) $item['user_id'];
    if (isset($context['greeting'])) {
        $type = $context['greeting'];
        $config = hr_greeting_types()[$type];
        $stmt = $pdo->prepare('SELECT name, COALESCE(NULLIF(TRIM(personal_email), ""), email) AS email FROM users
            WHERE id = ? AND is_active = 1 AND email_notifications_active = 1 AND substr(' . $config['column'] . ', 6, 5) = ?');
        $stmt->execute([$userId, substr($item['scheduled_day'], 5)]);
        $user = $stmt->fetch();
        if (!$user || trim($user['email']) === '') {
            return null;
        }
        $images = fetch_active_greeting_images($pdo, $type);
        if (!$images) {
            throw new RuntimeException('Não existem imagens ativas para a mensagem de parabéns.');
        }
        $image = $images[$type === 'work_anniversary' ? $userId % count($images) : 0];
        $path = __DIR__ . '/' . $image['file_path'];
        $attachments = is_file($path) ? [[
            'name' => (string) ($image['original_name'] ?: basename($path)),
            'mime' => (string) ($image['mime_type'] ?: 'image/png'),
            'content' => (string) file_get_contents($path),
        ]] : [];
        $body = str_replace('{name}', $user['name'], $config['body']);
        return ['email' => trim($user['email']), 'subject' => $config['subject'], 'greeting' => $type,
            'image_id' => (int) $image['id'],
            'payload' => taskforce_build_mail_payload($config['subject'], $body, nl2br(h($body)), $attachments)];
    }

    $stmt = $pdo->prepare('SELECT employee.name FROM users employee INNER JOIN users recipient ON recipient.id = ?
        WHERE employee.id = ? AND employee.is_active = 1 AND employee.citizen_card_expiry_date = ?
          AND recipient.is_active = 1 AND recipient.email_notifications_active = 1
          AND (recipient.is_admin = 1 OR recipient.access_profile = "RH") AND TRIM(recipient.email) = ?');
    $stmt->execute([$userId, $context['employee_id'], $context['expiry'], $context['email']]);
    $employeeName = $stmt->fetchColumn();
    if ($employeeName === false) {
        return null;
    }
    $expiry = DateTimeImmutable::createFromFormat('!Y-m-d', $context['expiry']);
    $expiryLabel = $expiry ? $expiry->format('d/m/Y') : $context['expiry'];
    $subject = '[GesTisser RH] Cartão de cidadão caducado - ' . $employeeName;
    $body = "O cartão de cidadão do colaborador {$employeeName} caducou em {$expiryLabel}.\n\n";
    $body .= 'Solicite ao colaborador a nova data de validade e atualize a respetiva ficha de utilizador.';
    return $context + ['subject' => $subject, 'payload' => taskforce_build_mail_payload($subject, $body, nl2br(h($body)))];
}

function prepare_scheduled_hr_alert(PDO $pdo, array $item)
{
    $stmt = $pdo->prepare('SELECT * FROM hr_alerts WHERE id = ? AND is_active = 1');
    $stmt->execute([(int) $item['alert_id']]);
    $alert = $stmt->fetch();
    if (!$alert || (int) $alert['schedule_start_at'] > (int) $item['scheduled_at']) {
        return null;
    }

    $userId = (int) $item['user_id'];
    $selected = parse_selected_user_ids((string) $alert['selected_user_ids']);
    if ($selected && !in_array($userId, $selected, true)) {
        return null;
    }
    $users = fetch_alert_recipient_users($pdo, [$userId]);
    if (!$users) {
        return null;
    }
    $user = $users[0];
    $date = HrAlertQueue::localTime((int) $item['scheduled_at']);
    $subject = '[GesTisser RH] ' . $alert['name'];
    $html = null;
    $attachments = [];
    if ($alert['alert_type'] === 'attendance_monthly_map') {
        $report = taskforce_generate_monthly_attendance_report($pdo, $user, $date);
        $pdf = $report['stored_pdf'] ?? null;
        if (empty($pdf['content'])) {
            throw new RuntimeException('Não foi possível guardar o PDF de assiduidade.');
        }
        $subject = (string) $report['subject'];
        $body = (string) $report['body'];
        $html = (string) ($report['html_body'] ?? '');
        $attachments[] = ['name' => (string) ($report['pdf_filename'] ?? $pdf['name'] ?? 'mapa-mensal.pdf'), 'mime' => 'application/pdf', 'content' => $pdf['content']];
    } else {
        $body = $alert['alert_type'] === 'absences_daily'
            ? build_absences_daily_body($pdo, $alert, $date)
            : build_generic_alert_body($alert, $date);
    }
    return ['email' => trim((string) $user['email']), 'subject' => $subject,
        'payload' => taskforce_build_mail_payload($subject, $body, $html, $attachments)];
}

$queue = null;
$exitCode = 0;
try {
    require_once __DIR__ . '/helpers.php';
    require_once __DIR__ . '/app/Services/HrAlertQueue.php';

    date_default_timezone_set('Europe/Lisbon');
    $now = time();
    $queue = new HrAlertQueue($pdo);
    $queue->migrate();
    $queue->start($now);
    $errors = $queue->enqueue($now, static function (array $alert) use ($pdo): array {
        return fetch_alert_recipient_users($pdo, parse_selected_user_ids((string) $alert['selected_user_ids']));
    });
    foreach ($errors as $error) {
        error_log($error);
    }
    $localNow = HrAlertQueue::localTime($now);
    enqueue_hr_greetings($pdo, $queue, $localNow);
    enqueue_expired_citizen_cards($pdo, $queue, $localNow);
    $queue->process($now, static function (array $item) use ($pdo) {
        return (int) $item['alert_id'] > 0
            ? prepare_scheduled_hr_alert($pdo, $item)
            : prepare_automatic_hr_alert($pdo, $item);
    }, static function (array $mail, string $key, callable $beforeAcceptance): array {
        if (!filter_var($mail['email'], FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $mail['email'] . $mail['subject'])) {
            return ['sent' => false, 'error' => 'Destinatário ou assunto inválido.'];
        }
        return taskforce_smtp_send_mail($mail['email'], $mail['subject'],
            $mail['payload']['body'], $mail['payload']['headers'], $key, $beforeAcceptance);
    });

    $queue->finish(time(), implode(' ', $errors));
} catch (Throwable $exception) {
    fwrite(STDERR, 'Cron Alertas RH: ' . $exception->getMessage() . PHP_EOL);
    if ($queue !== null) {
        try {
            $queue->finish(time(), 'Execução interrompida. Consulte a saída do Cron.');
        } catch (Throwable $statusException) {
            fwrite(STDERR, 'Falha ao registar o estado do Cron: ' . $statusException->getMessage() . PHP_EOL);
        }
    }
    $exitCode = 1;
} finally {
    fclose($lock);
}
exit($exitCode);
