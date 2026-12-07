<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/Services/HrAlertQueue.php';

function check_hr_queue($condition, string $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec("CREATE TABLE hr_alerts (
    id INTEGER PRIMARY KEY, is_active INTEGER, created_at TEXT, last_sent_at TEXT,
    send_time TEXT, schedule_frequency TEXT, weekdays_mask TEXT, monthly_day INTEGER, schedule_start_at INTEGER
)");
$pdo->exec("INSERT INTO hr_alerts VALUES (1, 1, '2026-03-01 10:00:00', '2026-03-26 08:15:00',
    '08:15', 'weekly', '1,2,3,4,5,6,7', 1, 0)");
$queue = new HrAlertQueue($pdo);
check_hr_queue($queue->status()['state'] === [], 'O painel deve abrir antes da primeira execução.');
$queue->migrate();
$first = strtotime('2026-03-26 12:00:00 UTC');
$later = strtotime('2026-03-30 12:00:00 UTC');
$getRecipients = static function (): array {
    return [['id' => 101], ['id' => 102]];
};
$queue->start($first);
$queue->enqueue($first, $getRecipients);
check_hr_queue($queue->status()['pending'] === 0, 'O envio legado do primeiro dia não deve ser repetido.');
$queue->finish($first);
$queue->start($later);
$queue->enqueue($later, $getRecipients);
$queue->enqueue($later, $getRecipients);
check_hr_queue($queue->status()['pending'] === 8, 'Quatro ocorrências em atraso para dois destinatários.');
$march30 = (int) $pdo->query("SELECT scheduled_at FROM hr_alert_deliveries WHERE scheduled_day = '2026-03-30' LIMIT 1")->fetchColumn();
check_hr_queue($march30 === strtotime('2026-03-30 07:15:00 UTC'), 'O horário local deve ser preservado na mudança para a hora de verão.');
$prepare = static function (array $item): array { return $item; };
$send = static function (array $item): array {
    if ((int) $item['id'] === 1) {
        return ['sent' => false, 'error' => 'Ligação indisponível.'];
    }
    if ((int) $item['id'] === 2) {
        return ['sent' => false, 'uncertain' => true, 'error' => 'Sem resposta.'];
    }
    return ['sent' => true];
};
check_hr_queue($queue->process($later, $prepare, $send) === 6, 'Uma falha de SMTP não deve bloquear as outras entregas.');
check_hr_queue($queue->status()['pending'] === 1 && $queue->status()['uncertain'] === 1, 'O painel deve distinguir a repetição da confirmação manual.');
$nextAttempt = max(time() + 301, $later);
$queue->process($nextAttempt, $prepare, static function (array $item, string $key): array {
    check_hr_queue($key === 'gestisser-rh-1', 'Apenas a entrega com falha confirmada deve ser repetida.');
    return ['sent' => true];
});
check_hr_queue((int) $pdo->query('SELECT COUNT(*) FROM hr_alert_delivery_attempts')->fetchColumn() === 9, 'Cada tentativa deve ser registada.');
$pdo->exec("UPDATE hr_alert_deliveries SET status = 'sending' WHERE id = 1");
$pdo->exec("INSERT INTO hr_alert_delivery_attempts (delivery_id, started_at, status) VALUES (1, 0, 'sending')");
$pdo->exec("UPDATE hr_alert_deliveries SET status = 'pending', retry_at = 0 WHERE id = 3");
$pdo->exec("INSERT INTO hr_alert_delivery_attempts (delivery_id, started_at, status) VALUES (3, 0, 'preparing')");
$queue->start($nextAttempt);
check_hr_queue($queue->status()['uncertain'] === 2, 'Uma interrupção durante o envio deve exigir confirmação.');
check_hr_queue($queue->status()['pending'] === 1, 'Uma interrupção antes da confirmação SMTP deve permitir nova tentativa.');
$queue->process($nextAttempt, $prepare, static function (array $item, string $key, callable $beforeAcceptance): array {
    $beforeAcceptance();
    check_hr_queue($key === 'gestisser-rh-3', 'A tentativa interrompida antes do SMTP deve ser retomada.');
    return ['sent' => true];
});
check_hr_queue($queue->status()['pending'] === 0, 'A entrega retomada deve sair da fila.');

$monthly = ['send_time' => '08:15', 'schedule_frequency' => 'monthly', 'monthly_day' => 31, 'weekdays_mask' => ''];
$dates = HrAlertQueue::dueDates($monthly, strtotime('2026-02-01 UTC'), strtotime('2026-03-01 UTC'));
check_hr_queue(count($dates) === 1 && $dates[0]->format('Y-m-d H:i') === '2026-02-28 08:15', 'O mês curto deve usar o último dia.');
echo "OK\n";
