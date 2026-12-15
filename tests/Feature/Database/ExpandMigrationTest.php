<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExpandMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_expand_schema_preserves_legacy_entry_points_and_adds_nullable_fields(): void
    {
        foreach (['migration_runs', 'migration_items', 'migration_exceptions', 'support_grants', 'support_audit_events', 'settlement_adjustments', 'goal_progress_history'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table {$table}");
        }

        $this->assertTrue(Schema::hasColumn('finance_scopes', 'business_timezone'));
        $this->assertTrue(Schema::hasColumn('transactions', 'currency_snapshot'));
        $this->assertTrue(Schema::hasColumn('team_settlement_batches', 'currency'));
        $this->assertTrue(Schema::hasColumn('team_settlement_payments', 'finance_operation_id'));
        $this->assertTrue(Schema::hasColumn('accounts', 'currency_locked_at'));
        $this->assertTrue(Schema::hasColumn('budgets', 'currency_snapshot'));
        $this->assertTrue(Schema::hasColumn('goals', 'opening_amount'));
        $this->assertTrue(Schema::hasColumn('transaction_category_overrides', 'reason'));
        $this->assertTrue(Schema::hasColumn('migration_items', 'before_data'));
        $this->assertTrue(Schema::hasColumn('migration_exceptions', 'resolved_by_user_id'));
        $this->assertFalse(Schema::hasColumn('transactions', 'project_sub_category_id'));
        $this->assertTrue(Schema::hasColumn('transactions', 'sub_category_id'));
        $this->assertTrue(Schema::hasColumn('team_settlement_payments', 'personal_transaction_id'));
    }

    public function test_migration_item_replay_key_is_unique_per_run_and_source(): void
    {
        $runId = DB::table('migration_runs')->insertGetId([
            'run_key' => 'w01-test',
            'status' => 'prepared',
            'rule_version' => '1.1.0',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('migration_items')->insert([
            'migration_run_id' => $runId,
            'source_table' => 'transactions',
            'source_key' => '101',
            'rule_version' => '1.1.0',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('migration_items')->insert([
            'migration_run_id' => $runId,
            'source_table' => 'transactions',
            'source_key' => '101',
            'rule_version' => '1.1.0',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_migration_item_allows_one_source_to_map_to_multiple_scopes(): void
    {
        $runId = DB::table('migration_runs')->insertGetId([
            'run_key' => 'split-test',
            'status' => 'prepared',
            'rule_version' => '1.1.0',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['organization:1', 'project:2'] as $scopeKey) {
            DB::table('migration_items')->insert([
                'migration_run_id' => $runId,
                'source_table' => 'accounts',
                'source_key' => '101',
                'target_scope_key' => $scopeKey,
                'rule_version' => '1.1.0',
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame(2, DB::table('migration_items')->where('migration_run_id', $runId)->count());
    }
}
