<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use Illuminate\Database\ConnectionInterface;
use JsonException;

/** Read-only checks for legacy data required by the period and currency migrations. */
final class LegacyDatabaseInspector
{
    public function __construct(private readonly ConnectionInterface $connection) {}

    /**
     * @param list<string> $available Migration filenames without .php
     * @return array{state: string, pending: list<string>, issues: list<string>}
     */
    public function inspect(array $available): array
    {
        $schema = $this->connection->getSchemaBuilder();
        $tables = array_values(array_filter(
            $schema->getTableListing(),
            static fn (string $name): bool => ! str_starts_with($name, 'sqlite_'),
        ));
        $applied = [];
        if ($schema->hasTable('migrations')) {
            if (! $schema->hasColumn('migrations', 'migration')) {
                return ['state' => 'blocked', 'pending' => [], 'issues' => ['invalid_migration_ledger']];
            }
            $applied = $this->connection->table('migrations')->pluck('migration')->all();
        }

        $report = (new MigrationLedger())->inspect($available, $applied, $tables !== []);
        if (in_array($report['state'], ['blocked', 'fresh'], true)) {
            return $report;
        }

        $newTables = [
            '2026_12_23_000001_create_scope_time_anchors' => ['scope_time_anchors', 'scope_time_anchor_history'],
            '2026_12_24_000003_add_team_settlement_currency_basis' => ['team_settlement_currency_bases', 'team_settlement_currency_allocations'],
            '2026_12_25_000001_add_team_split_currency_basis' => ['team_split_currency_bases'],
            '2026_12_25_000003_create_team_settlement_manual_rates' => ['team_settlement_manual_rates'],
            '2026_12_26_010000_create_scope_creation_requests' => ['scope_creation_requests'],
        ];
        foreach ($newTables as $migration => $targets) {
            if (! in_array($migration, $report['pending'], true)) {
                continue;
            }
            foreach ($targets as $table) {
                if ($schema->hasTable($table)) {
                    $report['issues'][] = 'pending_migration_target_exists:'.$table;
                }
            }
        }

        $required = [
            'finance_scopes' => ['id', 'metadata'],
            'budgets' => ['finance_scope_id', 'sub_category_id', 'period_start'],
            'settings' => ['user_id', 'key'],
            'accounts' => ['id', 'finance_scope_id', 'currency'],
            'transactions' => ['account_id', 'finance_scope_id', 'currency_snapshot'],
        ];
        foreach ($required as $table => $columns) {
            if (! $schema->hasTable($table) || ! $schema->hasColumns($table, $columns)) {
                $report['issues'][] = 'required_legacy_schema_missing:'.$table;
            }
        }
        $conditionalColumns = [
            '2026_12_23_000002_add_anchor_history_revision' => ['scope_time_anchor_history' => ['source_revision']],
            '2026_12_23_000003_add_scope_change_coordination' => [
                'finance_scopes' => ['data_revision', 'settings_version', 'active_change_id'],
                'migration_runs' => ['scope_id', 'from_settings_version', 'input_revision', 'options', 'result',
                    'preview_expires_at', 'published_at', 'lease_epoch', 'lease_until'],
            ],
            '2026_12_24_000001_add_global_settings_currency_catalog' => ['settings' => ['version', 'global_key']],
            '2026_12_24_000002_add_scope_currency_code' => ['finance_scopes' => ['currency_code']],
            '2026_12_25_000002_version_team_split_currency_history' => [
                'team_transaction_splits' => ['currency_generation'], 'team_split_currency_bases' => ['currency_generation'],
            ],
            '2026_12_25_000004_add_manual_settlement_components' => ['team_settlement_manual_rates' => ['component_allocations']],
        ];
        foreach ($conditionalColumns as $migration => $tablesAndColumns) {
            if (! in_array($migration, $report['pending'], true)) continue;
            foreach ($tablesAndColumns as $table => $columns) {
                if (! $schema->hasTable($table)) continue;
                foreach ($columns as $column) {
                    if ($schema->hasColumn($table, $column)) $report['issues'][] = 'pending_migration_column_exists:'.$table.'.'.$column;
                }
            }
        }
        if (in_array('2026_12_23_000004_add_period_key_v2', $report['pending'], true)) {
            if (! $schema->hasTable('team_settlement_batches')
                || ! $schema->hasColumns('team_settlement_batches', ['finance_scope_id', 'period_start', 'period_end'])) {
                $report['issues'][] = 'required_legacy_schema_missing:team_settlement_batches';
            }
            foreach (['budgets' => ['category_bucket', 'period_month', 'period_slot'],
                'team_settlement_batches' => ['period_slot']] as $table => $columns) {
                if (! $schema->hasTable($table)) continue;
                foreach ($columns as $column) {
                    if ($schema->hasColumn($table, $column)) {
                        $report['issues'][] = 'pending_migration_column_exists:'.$table.'.'.$column;
                    }
                }
            }
            $expectedIndexes = [
                'budgets' => ['budgets_scope_category_month_slot_unique', ['finance_scope_id', 'category_bucket', 'period_month', 'period_slot']],
                'team_settlement_batches' => ['team_batches_scope_period_slot_unique', ['finance_scope_id', 'period_start', 'period_end', 'period_slot']],
            ];
            foreach ($expectedIndexes as $table => [$name, $columns]) {
                if (! $schema->hasTable($table)) continue;
                foreach ($schema->getIndexes($table) as $index) {
                    if ($index['name'] === $name && (! $index['unique'] || $index['columns'] !== $columns)) {
                        $report['issues'][] = 'incompatible_index:'.$name;
                    }
                }
            }
        }
        if (in_array('2026_12_24_000001_add_global_settings_currency_catalog', $report['pending'], true)
            && $schema->hasTable('settings')) {
            $columns = $this->connection->getDriverName() === 'mysql' ? ['global_key'] : ['key'];
            foreach ($schema->getIndexes('settings') as $index) {
                if ($index['name'] === 'settings_global_key_unique' && (! $index['unique'] || $index['columns'] !== $columns)) {
                    $report['issues'][] = 'incompatible_index:settings_global_key_unique';
                }
            }
        }
        if ($report['issues'] !== []) {
            $report['state'] = 'blocked';

            return $report;
        }

        if ($this->connection->table('budgets')->whereNull('finance_scope_id')->exists()) {
            $report['issues'][] = 'budget_scope_missing';
        }
        if ($report['state'] === 'upgrade' && $this->connection->table('budgets')
            ->selectRaw('finance_scope_id, sub_category_id, substr(period_start, 1, 7) AS period_group')
            ->groupBy('finance_scope_id', 'sub_category_id')
            ->groupByRaw('substr(period_start, 1, 7)')->havingRaw('COUNT(*) > 1')->exists()) {
            $report['issues'][] = 'duplicate_budget_period';
        }
        if ($this->connection->table('settings')->whereNull('user_id')->select('key')
            ->groupBy('key')->havingRaw('COUNT(*) > 1')->exists()) {
            $report['issues'][] = 'duplicate_global_setting';
        }
        if ($this->connection->table('transactions as t')->leftJoin('accounts as a', 'a.id', '=', 't.account_id')
            ->whereNull('a.id')->exists()) {
            $report['issues'][] = 'orphan_transaction_account';
        }
        if ($this->connection->table('transactions as t')->join('accounts as a', 'a.id', '=', 't.account_id')
            ->where(function ($query): void {
                $query->whereNull('t.finance_scope_id')->orWhereNull('a.finance_scope_id')
                    ->orWhereColumn('t.finance_scope_id', '<>', 'a.finance_scope_id')
                    ->orWhereNull('t.currency_snapshot')->orWhere('t.currency_snapshot', '')
                    ->orWhereNull('a.currency')->orWhere('a.currency', '')
                    ->orWhereRaw('UPPER(t.currency_snapshot) <> UPPER(a.currency)');
            })->exists()) {
            $report['issues'][] = 'transaction_account_mismatch';
        }
        foreach ($this->connection->table('finance_scopes')->select('metadata')->whereNotNull('metadata')->cursor() as $scope) {
            try {
                if (! is_object(json_decode((string) $scope->metadata, false, 512, JSON_THROW_ON_ERROR))) {
                    $report['issues'][] = 'scope_metadata_invalid';
                    break;
                }
            } catch (JsonException) {
                $report['issues'][] = 'scope_metadata_invalid';
                break;
            }
        }

        if ($report['issues'] !== []) {
            $report['state'] = 'blocked';
        }

        return $report;
    }
}
