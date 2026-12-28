<?php

namespace Tests\Feature\Scopes;

use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimezoneChangeSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_period_schema_preflight_rejects_duplicate_budget_months_without_changing_rows(): void
    {
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Duplicate category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Duplicate leaf']);
        $attributes = ['finance_scope_id' => $scope->id, 'created_by_user_id' => $scope->owner_user_id,
            'sub_category_id' => $leaf->id, 'amount' => '100'];
        $first = \App\Models\Budget::create([...$attributes, 'period_start' => '2026-11-01']);
        DB::table('budgets')->where('id', $first->id)->update(['period_slot' => $first->id]);
        $second = \App\Models\Budget::create([...$attributes, 'period_start' => '2026-11-30']);
        $before = DB::table('budgets')->whereIn('id', [$first->id, $second->id])->orderBy('id')->get()->toArray();

        try {
            (require database_path('migrations/2026_12_23_000004_add_period_key_v2.php'))->up();
            $this->fail('A duplicate month must stop migration.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Duplicate budget', $exception->getMessage());
        }
        $this->assertEquals($before, DB::table('budgets')->whereIn('id', [$first->id, $second->id])->orderBy('id')->get()->toArray());
    }

    public function test_period_schema_adds_generated_month_bucket_and_slot_without_removing_old_indexes(): void
    {
        foreach (['category_bucket', 'period_month', 'period_slot'] as $column) {
            $this->assertTrue(Schema::hasColumn('budgets', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('team_settlement_batches', 'period_slot'));
        $budgetIndexes = collect(Schema::getIndexes('budgets'));
        $batchIndexes = collect(Schema::getIndexes('team_settlement_batches'));
        $this->assertTrue($budgetIndexes->contains(fn (array $index): bool => $index['name'] === 'budgets_period_scope_key_unique'));
        $this->assertTrue($budgetIndexes->contains(fn (array $index): bool => $index['name'] === 'budgets_scope_category_month_slot_unique'
            && $index['unique'] && $index['columns'] === ['finance_scope_id', 'category_bucket', 'period_month', 'period_slot']));
        $this->assertTrue($batchIndexes->contains(fn (array $index): bool => $index['name'] === 'team_settlement_batches_scope_period_unique'));
        $this->assertTrue($batchIndexes->contains(fn (array $index): bool => $index['name'] === 'team_batches_scope_period_slot_unique'
            && $index['unique'] && $index['columns'] === ['finance_scope_id', 'period_start', 'period_end', 'period_slot']));

        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Period schema', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Period schema leaf']);
        $budget = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $scope->owner_user_id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-11-30', 'amount' => '100']);
        $row = DB::table('budgets')->where('id', $budget->id)->first();
        $this->assertSame('leaf/'.$leaf->id, $row->category_bucket);
        $this->assertSame('2026-11-01', $row->period_month);
        $this->assertSame(0, (int) $row->period_slot);
        $migration = require database_path('migrations/2026_12_23_000004_add_period_key_v2.php');
        $migration->up();
        $this->assertSame('2026-11-01', DB::table('budgets')->where('id', $budget->id)->value('period_month'));
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $scope->owner_user_id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'amount' => '200']);
    }

    public function test_change_coordination_schema_has_version_preview_and_recovery_fields(): void
    {
        foreach (['data_revision', 'settings_version', 'active_change_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('finance_scopes', $column), $column);
        }
        foreach (['scope_id', 'from_settings_version', 'input_revision', 'options', 'result',
            'published_at', 'preview_expires_at', 'lease_epoch', 'lease_until'] as $column) {
            $this->assertTrue(Schema::hasColumn('migration_runs', $column), $column);
        }
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        $this->assertSame(0, (int) $scope->data_revision);
        $this->assertSame(0, (int) $scope->settings_version);
        $this->assertNull($scope->active_change_id);
        $migration = require database_path('migrations/2026_12_23_000003_add_scope_change_coordination.php');
        $migration->up();
        $this->assertTrue(Schema::hasColumn('finance_scopes', 'active_change_id'));
        if (DB::getDriverName() === 'sqlite') {
            $scopeForeignKeys = collect(DB::select("PRAGMA foreign_key_list('finance_scopes')"));
            $runForeignKeys = collect(DB::select("PRAGMA foreign_key_list('migration_runs')"));
            $this->assertTrue($scopeForeignKeys->contains(fn ($fk): bool => $fk->from === 'active_change_id' && $fk->table === 'migration_runs'));
            $this->assertTrue($runForeignKeys->contains(fn ($fk): bool => $fk->from === 'scope_id' && $fk->table === 'finance_scopes'));
            $this->assertNotNull(DB::table('sqlite_master')->where('type', 'index')->where('name', 'finance_scopes_org_code_unique')->value('sql'));
        }
    }
}
