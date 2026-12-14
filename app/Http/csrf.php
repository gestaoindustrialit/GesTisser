<?php
declare(strict_types=1);

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        if (!isset($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token']) || $_SESSION['_csrf_token'] === '') {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['_csrf_token'];
    }
}

if (!function_exists('csrf_input')) {
    function csrf_input(): string
    {
        return '<input type="hidden" name="_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
    }
}

if (!function_exists('validate_csrf_or_abort')) {
    function validate_csrf_or_abort(bool $strict = true): bool
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return true;
        }

        $submitted = $_POST['_token'] ?? '';
        $expected = $_SESSION['_csrf_token'] ?? '';
        $valid = is_string($submitted) && is_string($expected) && $submitted !== '' && $expected !== '' && hash_equals($expected, $submitted);

        if ($valid) {
            return true;
        }

        if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
            try {
                $stmt = $GLOBALS['pdo']->prepare('INSERT INTO csrf_failures(user_id, endpoint, ip_address) VALUES (?, ?, ?)');
                $stmt->execute([
                    isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null,
                    (string) ($_SERVER['SCRIPT_NAME'] ?? ''),
                    (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                ]);
            } catch (Throwable $error) {
                // A failed audit write must never authorize the request or replace the 419.
                error_log('[GesTisser] Falha ao registar recusa CSRF em ' . basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) . ' (' . $error->getCode() . ')');
            }
        }

        if ($strict) {
            http_response_code(419);
            header('Cache-Control: no-store');
            $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
            if ($page === 'login.php' || $page === 'shopfloor.php') {
                $retry = $page;
                if ($page === 'login.php' && (isset($_POST['pin_entry']) || ($_GET['mode'] ?? '') === 'pin')) {
                    $retry .= '?mode=pin';
                }
                header('Content-Type: text/html; charset=UTF-8');
                echo '<!doctype html><html lang="pt"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
                echo '<title>Atualizar sessão</title><main style="font:18px system-ui;max-width:32rem;margin:10vh auto;padding:1rem">';
                echo '<h1>Atualize a sessão</h1><p>O pedido não foi executado. Confirme o utilizador antes de repetir a ação.</p>';
                echo '<a style="display:inline-block;padding:1rem;background:#286ca2;color:white;border-radius:8px" href="' . $retry . '">Voltar e atualizar</a>';
                exit('<p>Referência 419 · CSRF</p></main></html>');
            }
            exit('Pedido inválido (CSRF).');
        }

        return false;
    }
}
