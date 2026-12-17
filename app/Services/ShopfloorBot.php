<?php

final class ShopfloorBot
{
    const NAME = 'Bot de Shopfloor';
    const ACCOUNT_ID = 1;
    const LOGIN_IDENTIFIER = 'shopfloor-technical-account';

    public static function account(PDO $pdo): array
    {
        return $pdo->query('SELECT * FROM shopfloor_technical_accounts WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    }

    public static function sessionAccount(PDO $pdo)
    {
        if (!isset($_SESSION['shopfloor_bot_version'])) {
            return null;
        }
        $account = self::account($pdo);
        if ((int) $account['is_active'] !== 1 || (int) $account['session_version'] !== $_SESSION['shopfloor_bot_version']) {
            unset($_SESSION['shopfloor_bot_version']);
            return null;
        }
        return $account;
    }

    public static function operations(PDO $pdo): array
    {
        return array_map('intval', $pdo->query('SELECT operation_id FROM shopfloor_technical_operations WHERE technical_account_id = 1')->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function audit(PDO $pdo, string $action, array $context = [])
    {
        log_app_event($pdo, null, $action, 'Executado pela conta técnica Bot de Shopfloor.', [
            'actor_type' => 'technical_account',
            'technical_account_id' => self::ACCOUNT_ID,
        ] + $context);
    }

    /** The allowlist is configured for machine operations that can run without a named operator. */
    public static function eligible(array $operation): bool
    {
        return (int) $operation['machine_required'] === 1
            && (int) $operation['labour_time_only'] === 0
            && (int) $operation['requires_quality'] === 0
            && trim((string) $operation['quality_points']) === ''
            && (int) $operation['checklist_template_id'] === 0
            && (int) $operation['requires_documents'] === 0
            && (int) $operation['requires_materials'] === 0;
    }

    public static function operationQuery(): string
    {
        return 'SELECT opo.*, op.is_active operation_active, op.requires_quality,
                   COALESCE(opo.requires_good_quantity, op.requires_good_quantity) requires_good_quantity,
                   COALESCE(opo.operation_code, op.code) code, COALESCE(opo.operation_name, op.name) name,
                   po.order_number, po.status order_status,
                   EXISTS(SELECT 1 FROM erp_production_order_documents d
                       WHERE d.production_order_id=po.id AND d.is_required=1) requires_documents,
                   (EXISTS(SELECT 1 FROM erp_production_order_material_reservations r
                       WHERE r.production_order_operation_id=opo.id)
                    OR EXISTS(SELECT 1 FROM erp_routing_step_materials m
                       WHERE m.routing_step_id=opo.routing_step_id)) requires_materials
                FROM erp_production_order_operations opo
                JOIN erp_operations op ON op.id=opo.operation_id
                JOIN erp_production_orders po ON po.id=opo.production_order_id';
    }

    public static function permits(array $operation, array $allowed): bool
    {
        return in_array((int) $operation['operation_id'], $allowed, true)
            && (int) $operation['operation_active'] === 1
            && in_array($operation['order_status'], ['Por iniciar', 'Em Produção', 'Em Pausa', 'Planeada', 'Em curso'], true)
            && self::eligible($operation);
    }
}
