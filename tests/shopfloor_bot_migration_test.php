<?php
declare(strict_types=1);

require_once __DIR__ . '/../migrations/shopfloor_bot.php';

function check_bot_migration(bool $condition, string $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
$pdo->exec('CREATE TABLE erp_operations (id INTEGER PRIMARY KEY)');
$pdo->exec('CREATE TABLE erp_work_centers (id INTEGER PRIMARY KEY)');
$pdo->exec('CREATE TABLE erp_user_permissions (user_id INTEGER REFERENCES users(id), permission TEXT)');
$pdo->exec('CREATE TABLE erp_operation_time_entries (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id),
    quantity_good REAL NOT NULL, ended_at TEXT, pause_seconds INTEGER DEFAULT 0
)');
$pdo->exec('CREATE INDEX idx_example ON erp_operation_time_entries(ended_at)');
$pdo->exec('CREATE TABLE stoppages (id INTEGER PRIMARY KEY, entry_id INTEGER REFERENCES erp_operation_time_entries(id) ON DELETE CASCADE)');
$pdo->exec("INSERT INTO users VALUES (7, 'Operador histórico')");
$pdo->exec("INSERT INTO erp_user_permissions VALUES (7, 'erp.shopfloor.execute')");
$pdo->exec("INSERT INTO erp_operation_time_entries VALUES (12, 7, 42, '2026-01-01', 123), (23, 7, 15, '2026-01-01', 0)");
$pdo->exec('DELETE FROM erp_operation_time_entries WHERE id=23');
$pdo->exec('INSERT INTO stoppages VALUES (1, 12)');

migrate_shopfloor_bot($pdo);
migrate_shopfloor_bot($pdo);

$old = $pdo->query('SELECT * FROM erp_operation_time_entries WHERE id=12')->fetch(PDO::FETCH_ASSOC);
check_bot_migration((int) $old['user_id'] === 7 && (float) $old['quantity_good'] === 42.0
    && (int) $old['pause_seconds'] === 123 && $old['technical_account_id'] === null, 'Execução histórica alterada.');
check_bot_migration((int) $pdo->query('SELECT entry_id FROM stoppages')->fetchColumn() === 12, 'Paragem histórica perdida.');
check_bot_migration($pdo->query('SELECT permission FROM erp_user_permissions')->fetchColumn() === 'erp.shopfloor.execute', 'Permissão histórica alterada.');
check_bot_migration($pdo->query('SELECT name FROM users')->fetchColumn() === 'Operador histórico', 'Utilizador histórico alterado.');
check_bot_migration((int) $pdo->query("SELECT seq FROM sqlite_sequence WHERE name='erp_operation_time_entries'")->fetchColumn() === 23, 'Sequência histórica perdida.');
check_bot_migration((bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE name='idx_example'")->fetchColumn(), 'Índice histórico perdido.');
check_bot_migration((int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1 && !$pdo->query('PRAGMA foreign_key_check')->fetchAll(), 'Referências inválidas.');
$account = $pdo->query('SELECT * FROM shopfloor_technical_accounts')->fetch(PDO::FETCH_ASSOC);
check_bot_migration((int) $account['is_active'] === 0 && $account['pin_code_hash'] === null
    && (int) $pdo->query('SELECT COUNT(*) FROM shopfloor_technical_operations')->fetchColumn() === 0, 'Bot ativado na migração.');
$pdo->exec('INSERT INTO erp_operation_time_entries(technical_account_id,quantity_good) VALUES (1, 5)');
check_bot_migration((int) $pdo->lastInsertId() === 24, 'A migração reutilizou um ID histórico.');
try {
    $pdo->exec('INSERT INTO erp_operation_time_entries(user_id,technical_account_id,quantity_good) VALUES (7, 1, 9)');
    $rejected = false;
} catch (PDOException $exception) {
    $rejected = true;
}
check_bot_migration($rejected, 'A execução aceitou dois tipos de ator.');
echo "Migração do Bot de Shopfloor validada.\n";
