<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql'], true)) {
            throw new RuntimeException('Period key expansion supports SQLite and MySQL only.');
        }
        if (DB::table('budgets')->whereNull('finance_scope_id')->exists()) {
            throw new RuntimeException('Budget scope must be resolved before period key expansion.');
        }
        $duplicate = DB::table('budgets')->selectRaw('finance_scope_id, sub_category_id, substr(period_start, 1, 7) AS period_group')
            ->groupBy('finance_scope_id', 'sub_category_id')->groupByRaw('substr(period_start, 1, 7)')
            ->havingRaw('count(*) > 1')->exists();
        if ($duplicate) {
            throw new RuntimeException('Duplicate budget scope, category and month require review before period key expansion.');
        }

        $budgetColumns = $driver === 'sqlite' ? [
            'category_bucket' => "TEXT GENERATED ALWAYS AS (CASE WHEN sub_category_id IS NULL THEN 'all' ELSE 'leaf/' || sub_category_id END) VIRTUAL",
            'period_month' => "DATE GENERATED ALWAYS AS (date(period_start, 'start of month')) VIRTUAL",
            'period_slot' => 'INTEGER NOT NULL DEFAULT 0',
        ] : [
            'category_bucket' => "VARCHAR(40) GENERATED ALWAYS AS (CASE WHEN sub_category_id IS NULL THEN 'all' ELSE concat('leaf/', sub_category_id) END) VIRTUAL",
            'period_month' => 'DATE GENERATED ALWAYS AS (date_sub(period_start, interval (dayofmonth(period_start) - 1) day)) VIRTUAL',
            'period_slot' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
        ];
        foreach ($budgetColumns as $name => $definition) {
            if (! Schema::hasColumn('budgets', $name)) DB::statement("ALTER TABLE budgets ADD COLUMN {$name} {$definition}");
        }
        if (! Schema::hasColumn('team_settlement_batches', 'period_slot')) {
            $type = $driver === 'sqlite' ? 'INTEGER' : 'BIGINT UNSIGNED';
            DB::statement("ALTER TABLE team_settlement_batches ADD COLUMN period_slot {$type} NOT NULL DEFAULT 0");
        }
        $this->addIndex('budgets', 'budgets_scope_category_month_slot_unique', ['finance_scope_id', 'category_bucket', 'period_month', 'period_slot']);
        $this->addIndex('team_settlement_batches', 'team_batches_scope_period_slot_unique', ['finance_scope_id', 'period_start', 'period_end', 'period_slot']);
    }

    private function addIndex(string $table, string $name, array $columns): void
    {
        $existing = collect(Schema::getIndexes($table))->first(fn (array $index): bool => $index['name'] === $name);
        if ($existing) {
            if (! $existing['unique'] || $existing['columns'] !== $columns) {
                throw new RuntimeException("Existing {$name} has an incompatible definition; manual review is required.");
            }
            return;
        }
        Schema::table($table, fn (\Illuminate\Database\Schema\Blueprint $blueprint) => $blueprint->unique($columns, $name));
    }

    public function down(): void
    {
        throw new RuntimeException('Period key expansion requires an approved data-preserving reversal.');
    }
};
