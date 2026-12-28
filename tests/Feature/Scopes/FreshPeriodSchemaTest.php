<?php

namespace Tests\Feature\Scopes;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FreshPeriodSchemaTest extends TestCase
{
    public function test_new_empty_database_builds_v2_period_constraints_without_creating_legacy_indexes(): void
    {
        $connection = DB::connection();
        $allowed = ($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:')
            || ($connection->getDriverName() === 'mysql' && $connection->getDatabaseName() === 'finmanage_p01_test');
        if (! $allowed) $this->fail('This destructive fixture is restricted to the approved test databases.');
        config(['finmanage.fresh_period_schema_v2' => true]);
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        $budgets = collect(Schema::getIndexes('budgets'));
        $batches = collect(Schema::getIndexes('team_settlement_batches'));
        $this->assertFalse($budgets->contains(fn ($index) => $index['name'] === 'budgets_period_scope_key_unique'));
        $this->assertFalse($batches->contains(fn ($index) => $index['name'] === 'team_settlement_batches_scope_period_unique'));
        $this->assertTrue($budgets->contains(fn ($index) => $index['name'] === 'budgets_scope_category_month_slot_unique' && $index['unique']));
        $this->assertTrue($batches->contains(fn ($index) => $index['name'] === 'team_batches_scope_period_slot_unique' && $index['unique']));

        $firstUser = \App\Models\User::factory()->create();
        $secondUser = \App\Models\User::factory()->create();
        $firstScope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($firstUser);
        $secondScope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($secondUser);
        $all = ['sub_category_id' => null, 'period_start' => '2026-11-01', 'amount' => '100'];
        \App\Models\Budget::create([...$all, 'finance_scope_id' => $firstScope->id, 'created_by_user_id' => $firstUser->id]);
        \App\Models\Budget::create([...$all, 'finance_scope_id' => $secondScope->id, 'created_by_user_id' => $secondUser->id]);
        $this->assertSame(2, DB::table('budgets')->whereNull('sub_category_id')->count());
        try {
            \App\Models\Budget::create([...$all, 'finance_scope_id' => $firstScope->id, 'created_by_user_id' => $firstUser->id]);
            $this->fail('The same scope cannot have two total budgets for one month.');
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            $this->assertTrue(true);
        }
        $category = \App\Models\Category::create(['finance_scope_id' => $firstScope->id, 'name' => 'Period', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $firstScope->id, 'category_id' => $category->id, 'name' => 'Leaf']);
        $attrs = ['finance_scope_id' => $firstScope->id, 'created_by_user_id' => $firstUser->id, 'sub_category_id' => $leaf->id, 'amount' => '100'];
        $november = \App\Models\Budget::create([...$attrs, 'period_start' => '2026-11-01']);
        $december = \App\Models\Budget::create([...$attrs, 'period_start' => '2026-12-01']);
        app(\App\Services\Scopes\PeriodSlotMove::class)->run($firstScope, 'budgets', [$november->id, $december->id], function () use ($november, $december): void {
            DB::table('budgets')->where('id', $november->id)->update(['period_start' => '2026-12-01']);
            DB::table('budgets')->where('id', $december->id)->update(['period_start' => '2026-11-01']);
        });
        $this->assertSame('2026-12-01', $november->fresh()->period_start->toDateString());
        $this->assertSame('2026-11-01', $december->fresh()->period_start->toDateString());
        $this->assertSame(0, DB::table('budgets')->where('period_slot', '<>', 0)->count());
        $firstBatch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $firstScope->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
        $secondBatch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $firstScope->id, 'period_start' => '2026-12-01', 'period_end' => '2026-12-31']);
        app(\App\Services\Scopes\PeriodSlotMove::class)->run($firstScope, 'team_settlement_batches', [$firstBatch->id, $secondBatch->id], function () use ($firstBatch, $secondBatch): void {
            DB::table('team_settlement_batches')->where('id', $firstBatch->id)->update(['period_start' => '2026-12-01', 'period_end' => '2026-12-31']);
            DB::table('team_settlement_batches')->where('id', $secondBatch->id)->update(['period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
        });
        $this->assertSame('2026-12-01', $firstBatch->fresh()->period_start->toDateString());
        $this->assertSame('2026-11-01', $secondBatch->fresh()->period_start->toDateString());
        $this->assertSame(0, DB::table('team_settlement_batches')->where('period_slot', '<>', 0)->count());
        try {
            (require database_path('migrations/2026_07_03_020000_create_projects_and_enable_project_finance.php'))->up();
            $this->fail('Fresh schema mode must reject a database containing user data.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Fresh period schema mode requires an empty', $exception->getMessage());
        }
        $this->assertSame(2, DB::table('users')->count());
    }
}
