<?php
require_once __DIR__ . '/helpers.php';
require_login();

$userId = (int) $_SESSION['user_id'];
if (!is_admin($pdo, $userId)) {
    http_response_code(403);
    exit('Acesso reservado a administradores.');
}

$catalog = $pdo->query('SELECT id, code, name, is_active FROM erp_operations ORDER BY code')->fetchAll(PDO::FETCH_ASSOC);
$flashError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validate_csrf_or_abort(true);
    $active = isset($_POST['is_active']);
    $pin = (string) ($_POST['pin'] ?? '');
    $requested = array_values(array_unique(array_map('intval', (array) ($_POST['operation_ids'] ?? []))));
    $operationIds = array_values(array_intersect($requested, array_map('intval', array_column($catalog, 'id'))));
    if ($pin !== '' && !preg_match('/\A[0-9]{6}\z/', $pin)) {
        $flashError = 'Indique um PIN de seis dígitos.';
    } elseif ($requested !== $operationIds) {
        $flashError = 'A lista inclui uma operação inválida.';
    } else {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $account = ShopfloorBot::account($pdo);
            $hash = $pin === '' ? $account['pin_code_hash'] : password_hash($pin, PASSWORD_DEFAULT);
            if ($active && !$hash) {
                $flashError = 'Defina o PIN antes de ativar a conta.';
            } else {
                if ($pin !== '' && !$hash) {
                    throw new RuntimeException('Não foi possível guardar o PIN.');
                }
                $pdo->prepare('UPDATE shopfloor_technical_accounts
                    SET pin_code_hash = ?, is_active = ?, session_version = session_version + ?
                    WHERE id = ?')->execute([$hash, (int) $active, (int) ($pin !== '' || (int) $account['is_active'] !== (int) $active), ShopfloorBot::ACCOUNT_ID]);
                $pdo->prepare('DELETE FROM shopfloor_technical_operations WHERE technical_account_id = ?')
                    ->execute([ShopfloorBot::ACCOUNT_ID]);
                $insert = $pdo->prepare('INSERT INTO shopfloor_technical_operations(technical_account_id, operation_id) VALUES (?, ?)');
                foreach ($operationIds as $operationId) {
                    $insert->execute([ShopfloorBot::ACCOUNT_ID, $operationId]);
                }
                log_app_event($pdo, $userId, 'shopfloor.bot.configure', 'Configuração da conta técnica Bot de Shopfloor alterada.', [
                    'technical_account_id' => ShopfloorBot::ACCOUNT_ID,
                    'active' => $active,
                    'pin_changed' => $pin !== '',
                    'operation_ids' => $operationIds,
                ]);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            $pdo->exec('ROLLBACK');
            throw $exception;
        }
        if ($flashError === null) {
            redirect('shopfloor_bot_settings.php?saved=1');
        }
    }
}

$account = ShopfloorBot::account($pdo);
$allowed = ShopfloorBot::operations($pdo);
$pageTitle = ShopfloorBot::NAME;
require __DIR__ . '/partials/header.php';
?>
<h1 class="h3"><?= h(ShopfloorBot::NAME) ?></h1>
<?php if ($flashError): ?>
    <div class="alert alert-danger"><?= h($flashError) ?></div>
<?php elseif (isset($_GET['saved'])): ?>
    <div class="alert alert-success">Configuração guardada.</div>
<?php endif; ?>
<form method="post" class="card card-body vstack gap-3">
    <?= csrf_input() ?>
    <label>PIN de seis dígitos
        <input class="form-control" type="password" name="pin" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="new-password">
    </label>
    <?php if ($account['pin_code_hash']): ?><p class="form-text mb-0">Deixe o campo vazio para conservar o PIN atual.</p><?php endif; ?>
    <label><input class="form-check-input" type="checkbox" name="is_active" <?= (int) $account['is_active'] === 1 ? 'checked' : '' ?>> Conta ativa</label>
    <fieldset>
        <legend class="h5">Operações autorizadas</legend>
        <p>Selecione apenas operações de máquina que possam ser executadas sem identificar um colaborador.</p>
        <?php foreach ($catalog as $operation): ?>
            <label class="d-block">
                <input class="form-check-input" type="checkbox" name="operation_ids[]" value="<?= (int) $operation['id'] ?>"
                    <?= in_array((int) $operation['id'], $allowed, true) ? 'checked' : '' ?>>
                <?= h($operation['code'] . ' · ' . $operation['name']) ?><?= (int) $operation['is_active'] === 1 ? '' : ' (inativa)' ?>
            </label>
        <?php endforeach; ?>
    </fieldset>
    <div><button class="btn btn-primary">Guardar</button></div>
</form>
<?php require __DIR__ . '/partials/footer.php'; ?>
