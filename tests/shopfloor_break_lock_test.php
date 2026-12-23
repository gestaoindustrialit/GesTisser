<?php
// Exercise the real POST handler with a second SQLite connection holding the write lock.
$dir = sys_get_temp_dir() . '/break-edit-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
mkdir($dir . '/partials');
try {
    $page = $dir . '/shopfloor_break_reasons.php';
    copy(dirname(__DIR__) . '/shopfloor_break_reasons.php', $page);
    touch($dir . '/partials/header.php');
    touch($dir . '/partials/footer.php');
    file_put_contents($dir . '/helpers.php', <<<'PHP'
<?php
function require_login() {}
function current_user($pdo) { return ['is_admin' => 1]; }
function h($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
$pdo = new PDO('sqlite:' . __DIR__ . '/db.sqlite');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA busy_timeout=25');
$_SESSION = ['user_id' => 1];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['action' => 'update_entry', 'entry_id' => 1, 'user_id' => 1, 'break_reason_id' => 1,
    'started_at' => '2026-01-02T09:32:15', 'ended_at' => $argv[1], 'comment' => 'Editado'];
register_shutdown_function(function () use ($pdo) {
    // PHP 7.0 inTransaction() cannot detect a transaction opened with SQL BEGIN.
    $pdo->exec('BEGIN');
    $pdo->exec('ROLLBACK');
    echo 'status=' . (http_response_code() ?: 200);
});
PHP
    );
    $writer = new PDO('sqlite:' . $dir . '/db.sqlite');
    $writer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $writer->exec("PRAGMA journal_mode=WAL;
        CREATE TABLE users(id INTEGER PRIMARY KEY, name, username);
        CREATE TABLE shopfloor_break_reasons(id INTEGER PRIMARY KEY, code, label, notes, planned_seconds, break_type, requires_comment, is_active);
        CREATE TABLE shopfloor_break_entries(id INTEGER PRIMARY KEY, user_id, break_reason_id, break_type, comment, started_at, ended_at);
        INSERT INTO users VALUES (1,'Teste','teste');
        INSERT INTO shopfloor_break_reasons VALUES (1,'01','Lanche',NULL,600,'Pausa',0,1);
        INSERT INTO shopfloor_break_entries VALUES (1,1,1,'Pausa','Original','2026-01-02 09:30:00',NULL);");
    $post = function ($end = '2026-01-02T09:42:37') use ($page) {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($page) . ' ' . escapeshellarg($end);
        exec($command . ' 2>&1', $lines, $code);
        if ($code !== 0) {
            throw new RuntimeException(implode("\n", $lines));
        }
        return implode("\n", $lines);
    };
    $read = function () use ($writer) {
        return $writer->query('SELECT comment, started_at, ended_at FROM shopfloor_break_entries')->fetchAll(PDO::FETCH_NUM);
    };
    $before = $read();
    $writer->exec('BEGIN IMMEDIATE');
    $body = $post();
    $writer->exec('ROLLBACK');
    if (strpos($body, 'A base de dados está ocupada') === false || strpos($body, 'alert-success') !== false
        || strpos($body, 'status=200') === false || $read() !== $before) {
        throw new RuntimeException('O bloqueio deve mostrar um aviso e manter o registo intacto.');
    }
    $body = $post('2026-01-02T09:32:14');
    if (strpos($body, 'A data de fim não pode ser anterior') === false || strpos($body, 'status=200') === false
        || $read() !== $before) {
        throw new RuntimeException('Uma hora de fim anterior ao início deve cancelar a edição.');
    }
    if (strpos($post(), 'status=303') === false || $read() !== [['Editado', '2026-01-02 09:32:15', '2026-01-02 09:42:37']]) {
        throw new RuntimeException('Após libertar o bloqueio, a edição deve guardar os segundos e redirecionar.');
    }
    echo "Edição de pausas com e sem bloqueio SQLite validada.\n";
} finally {
    $writer = $read = null;
    foreach (glob($dir . '/partials/*') as $file) unlink($file);
    rmdir($dir . '/partials');
    foreach (glob($dir . '/*') as $file) unlink($file);
    rmdir($dir);
}
