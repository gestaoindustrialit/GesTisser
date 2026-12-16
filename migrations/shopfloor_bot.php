<?php

function migrate_shopfloor_bot(PDO $pdo)
{
    $table = 'erp_operation_time_entries';
    $schema = "SELECT sql FROM sqlite_master WHERE type='table' AND name='erp_operation_time_entries'";
    if (strpos((string) $pdo->query($schema)->fetchColumn(), 'technical_account_id') !== false) {
        return;
    }

    // Rebuild using SQLite's create-copy-drop-rename procedure. The existing
    // table definition also includes columns added by earlier ERP migrations.
    $foreignKeys = (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn();
    $pdo->exec('PRAGMA foreign_keys = OFF');
    $transactionStarted = false;
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $transactionStarted = true;
        $definition = (string) $pdo->query($schema)->fetchColumn();
        if (strpos($definition, 'technical_account_id') === false) {
            $existingViolations = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
            $pdo->exec('CREATE TABLE shopfloor_technical_accounts (
                id INTEGER PRIMARY KEY CHECK(id = 1),
                pin_code_hash TEXT,
                is_active INTEGER NOT NULL DEFAULT 0 CHECK(is_active IN (0, 1)),
                session_version INTEGER NOT NULL DEFAULT 0,
                CHECK(is_active = 0 OR pin_code_hash IS NOT NULL)
            )');
            $pdo->exec('CREATE TABLE shopfloor_technical_operations (
                technical_account_id INTEGER NOT NULL REFERENCES shopfloor_technical_accounts(id),
                operation_id INTEGER NOT NULL REFERENCES erp_operations(id) ON DELETE CASCADE,
                PRIMARY KEY (technical_account_id, operation_id)
            )');
            $pdo->exec('INSERT INTO shopfloor_technical_accounts(id) VALUES (1)');

            $objects = $pdo->query("SELECT sql FROM sqlite_master WHERE tbl_name='$table' AND type IN ('index','trigger') AND sql IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
            $sequence = (int) $pdo->query("SELECT seq FROM sqlite_sequence WHERE name='$table'")->fetchColumn();
            $columns = $pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_COLUMN, 1);
            $columnList = implode(', ', array_map(function ($column) {
                return '"' . str_replace('"', '""', $column) . '"';
            }, $columns));
            $newDefinition = preg_replace('/^CREATE TABLE\s+(?:"erp_operation_time_entries"|erp_operation_time_entries)\s*\(/i', 'CREATE TABLE erp_operation_time_entries_new (', $definition, 1, $renamed);
            $newDefinition = preg_replace('/\buser_id\s+INTEGER\s+NOT NULL\b/i', 'user_id INTEGER,
                technical_account_id INTEGER REFERENCES shopfloor_technical_accounts(id),
                execution_work_center_id INTEGER REFERENCES erp_work_centers(id) ON DELETE SET NULL', $newDefinition, 1, $changed);
            if ($renamed !== 1 || $changed !== 1 || substr($newDefinition, -1) !== ')') {
                throw new RuntimeException('Estrutura dos registos de produção incompatível com a migração.');
            }
            $pdo->exec(substr($newDefinition, 0, -1) . ',
                CHECK ((user_id IS NULL) <> (technical_account_id IS NULL)))');
            $pdo->exec("INSERT INTO erp_operation_time_entries_new ($columnList) SELECT $columnList FROM $table");
            $pdo->exec("DROP TABLE $table");
            $pdo->exec("ALTER TABLE erp_operation_time_entries_new RENAME TO $table");
            foreach ($objects as $sql) {
                $pdo->exec($sql);
            }
            if ($sequence > (int) $pdo->query("SELECT seq FROM sqlite_sequence WHERE name='$table'")->fetchColumn()) {
                $pdo->exec("DELETE FROM sqlite_sequence WHERE name='$table'");
                $pdo->prepare('INSERT INTO sqlite_sequence(name, seq) VALUES (?, ?)')->execute([$table, $sequence]);
            }
            $pdo->exec('CREATE UNIQUE INDEX idx_shopfloor_technical_open
                ON erp_operation_time_entries(technical_account_id)
                WHERE technical_account_id IS NOT NULL AND ended_at IS NULL');
            foreach ($pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC) as $violation) {
                if (!in_array($violation, $existingViolations, true)) {
                    throw new RuntimeException('A migração introduziu uma referência inválida.');
                }
            }
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $exception) {
        if ($transactionStarted) {
            $pdo->exec('ROLLBACK');
        }
        throw $exception;
    } finally {
        $pdo->exec('PRAGMA foreign_keys = ' . ($foreignKeys ? 'ON' : 'OFF'));
    }
}
