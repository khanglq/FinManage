<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use Illuminate\Database\ConnectionInterface;

/** Checks that the schema needed by historical reconciliation actually exists. */
final class PostMigrationVerifier
{
    public function __construct(private readonly ConnectionInterface $connection) {}

    /** @return list<string> */
    public function issues(): array
    {
        $required = [
            'finance_scopes' => ['id', 'type', 'status', 'deleted_at', 'metadata', 'business_timezone', 'currency_code', 'settings_version', 'data_revision', 'active_change_id'],
            'scope_time_anchors' => ['id', 'scope_id'],
            'users' => ['id', 'status', 'deleted_at'],
            'accounts' => ['id', 'finance_scope_id', 'currency', 'opening_balance', 'deleted_at'],
            'transactions' => ['id', 'finance_scope_id', 'account_id', 'currency_snapshot', 'amount', 'status', 'deleted_at'],
            'budgets' => ['id', 'finance_scope_id', 'currency_snapshot', 'amount', 'deleted_at'],
            'goals' => ['id', 'finance_scope_id', 'name', 'account_id', 'opening_amount', 'target_amount', 'deposit_amount', 'deleted_at'],
            'goal_progress_history' => ['id', 'goal_id', 'amount'],
            'team_settlement_batches' => ['id', 'finance_scope_id', 'currency', 'status'],
            'team_transaction_splits' => ['id', 'finance_scope_id'],
            'team_member_settlements' => ['id', 'finance_scope_id'],
            'team_settlement_payments' => ['id', 'finance_scope_id'],
            'team_contributions' => ['id', 'finance_scope_id', 'finance_operation_id', 'contributor_user_id', 'entry_mode', 'amount'],
            'finance_operation_transactions' => ['id', 'finance_operation_id', 'transaction_id', 'role'],
            'settings' => ['user_id', 'key', 'value', 'version'],
            'migration_runs' => ['id', 'run_key', 'run_type', 'scope_id', 'started_by_user_id', 'config_digest', 'result'],
            'migration_items' => ['id', 'migration_run_id', 'source_fingerprint', 'status'],
            'migration_exceptions' => ['migration_run_id', 'migration_item_id', 'code', 'status', 'resolved_by_user_id', 'resolved_at'],
            'permissions' => ['id', 'name', 'guard_name'],
            'roles' => ['id', 'guard_name', 'finance_scope_id'],
            'model_has_roles' => ['role_id', 'model_type', 'model_id', 'finance_scope_id'],
            'role_has_permissions' => ['role_id', 'permission_id'],
            'model_has_permissions' => ['permission_id', 'model_type', 'model_id', 'finance_scope_id'],
        ];
        $schema = $this->connection->getSchemaBuilder();
        $issues = [];
        foreach ($required as $table => $columns) {
            if (! $schema->hasTable($table) || ! $schema->hasColumns($table, $columns)) $issues[] = 'missing_reconciliation_schema:'.$table;
        }
        $indexes = [
            'budgets' => ['budgets_scope_category_month_slot_unique', ['finance_scope_id', 'category_bucket', 'period_month', 'period_slot']],
            'team_settlement_batches' => ['team_batches_scope_period_slot_unique', ['finance_scope_id', 'period_start', 'period_end', 'period_slot']],
            'settings' => ['settings_global_key_unique', [$this->connection->getDriverName() === 'mysql' ? 'global_key' : 'key']],
        ];
        foreach ($indexes as $table => [$name, $columns]) {
            if (! $schema->hasTable($table)) continue;
            $matching = false;
            foreach ($schema->getIndexes($table) as $index) {
                if ($index['name'] === $name && $index['unique'] && $index['columns'] === $columns) $matching = true;
            }
            if (! $matching) $issues[] = 'missing_or_incompatible_index:'.$name;
        }
        return $issues;
    }
}
