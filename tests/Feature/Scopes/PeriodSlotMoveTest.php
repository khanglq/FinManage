<?php

namespace Tests\Feature\Scopes;

use App\Models\Budget;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\TeamSettlementBatch;
use App\Models\User;
use App\Services\Scopes\PeriodSlotMove;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PeriodSlotMoveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $connection = DB::connection();
        if ($connection->getDriverName() === 'sqlite') {
            if ($connection->getDatabaseName() !== ':memory:') throw new \RuntimeException('Only approved in-memory SQLite is allowed.');
        } elseif ($connection->getDriverName() === 'mysql') {
            $config = $connection->getConfig();
            if (($config['host'] ?? null) !== '127.0.0.1' || (string) ($config['port'] ?? '') !== '3306'
                || $connection->getDatabaseName() !== 'finmanage_p01_test' || ! empty($config['url']) || ! empty($config['unix_socket'])) {
                throw new \RuntimeException('Only the approved local MySQL test database is allowed.');
            }
        } else throw new \RuntimeException('Unsupported test database.');
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        Schema::table('budgets', fn ($table) => $table->dropUnique('budgets_period_scope_key_unique'));
        Schema::table('team_settlement_batches', fn ($table) => $table->dropUnique('team_settlement_batches_scope_period_unique'));
    }

    public function test_swapping_periods_is_atomic_and_failed_move_restores_dates_and_slots(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Swap category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Swap leaf']);
        $attributes = ['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id, 'sub_category_id' => $leaf->id, 'amount' => '100'];
        $first = Budget::create([...$attributes, 'period_start' => '2026-11-01']);
        $second = Budget::create([...$attributes, 'period_start' => '2026-12-01']);
        $firstBatch = TeamSettlementBatch::create(['finance_scope_id' => $scope->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
        $secondBatch = TeamSettlementBatch::create(['finance_scope_id' => $scope->id, 'period_start' => '2026-12-01', 'period_end' => '2026-12-31']);
        $mover = app(PeriodSlotMove::class);
        $revisionBeforeMove = (int) $scope->fresh()->data_revision;
        $mover->run($scope, 'budgets', [$first->id, $second->id], function () use ($scope, $first, $second, $mover, $firstBatch, $secondBatch): void {
            DB::table('budgets')->where('id', $first->id)->update(['period_start' => '2026-12-01']);
            DB::table('budgets')->where('id', $second->id)->update(['period_start' => '2026-11-01']);
            $mover->run($scope, 'team_settlement_batches', [$firstBatch->id, $secondBatch->id], function () use ($firstBatch, $secondBatch): void {
                DB::table('team_settlement_batches')->where('id', $firstBatch->id)->update(['period_start' => '2026-12-01', 'period_end' => '2026-12-31']);
                DB::table('team_settlement_batches')->where('id', $secondBatch->id)->update(['period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
            });
        });
        $this->assertSame('2026-12-01', $first->fresh()->period_start->toDateString());
        $this->assertSame('2026-11-01', $second->fresh()->period_start->toDateString());
        $this->assertSame('2026-12-01', $firstBatch->fresh()->period_start->toDateString());
        $this->assertSame('2026-11-01', $secondBatch->fresh()->period_start->toDateString());
        $this->assertSame(0, DB::table('budgets')->where('period_slot', '<>', 0)->count());
        $this->assertSame(0, DB::table('team_settlement_batches')->where('period_slot', '<>', 0)->count());
        $this->assertGreaterThan($revisionBeforeMove, (int) $scope->fresh()->data_revision, 'A standalone move must invalidate old previews.');
        $otherUser = User::factory()->create();
        $otherScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($otherUser);
        $otherCategory = Category::create(['finance_scope_id' => $otherScope->id, 'name' => 'Other category', 'type' => 'expense']);
        $otherLeaf = SubCategory::create(['finance_scope_id' => $otherScope->id, 'category_id' => $otherCategory->id, 'name' => 'Other leaf']);
        Budget::create(['finance_scope_id' => $otherScope->id, 'created_by_user_id' => $otherUser->id,
            'sub_category_id' => $otherLeaf->id, 'period_start' => '2026-12-01', 'amount' => '50']);
        $this->assertSame(2, DB::table('budgets')->where('period_month', '2026-12-01')->count());
        try {
            Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
                'sub_category_id' => $leaf->id, 'period_start' => '2026-12-15', 'amount' => '50']);
            $this->fail('The same scope and month must remain unique.');
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            $this->assertTrue(true);
        }
        try {
            $mover->run($scope, 'budgets', [$first->id, $second->id], function () use ($first): void {
                DB::table('budgets')->where('id', $first->id)->update(['period_start' => '2026-10-01']);
                throw new \RuntimeException('Injected slot failure');
            });
            $this->fail('The move should fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected slot failure', $exception->getMessage());
        }
        $this->assertSame('2026-12-01', $first->fresh()->period_start->toDateString());
        $this->assertSame('2026-11-01', $second->fresh()->period_start->toDateString());
        $this->assertSame(0, DB::table('budgets')->where('period_slot', '<>', 0)->count());
    }

    public function test_timezone_conversion_works_after_switching_the_budget_index(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Conversion', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Conversion leaf']);
        $budget = Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-01', 'amount' => '100']);
        $preview = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class)->create($scope->fresh(), $user, 'America/Los_Angeles');
        $usedTemporarySlot = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$usedTemporarySlot, $budget): void {
            if (preg_match('/update [`"]?budgets[`"]? set [`"]?period_slot[`"]? = \?/i', $event->sql)
                && ($event->bindings[0] ?? null) === $budget->id) $usedTemporarySlot = true;
        });
        app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $user, (string) \Illuminate\Support\Str::uuid());
        $this->assertTrue($usedTemporarySlot, 'The published conversion must use the slot-capable path after cutover.');
        $this->assertSame('2026-11-30', $budget->fresh()->period_start->toDateString());
        $this->assertSame(0, (int) DB::table('budgets')->where('id', $budget->id)->value('period_slot'));
        $this->assertSame('America/Los_Angeles', $scope->fresh()->business_timezone);
    }

    public function test_team_conversion_after_index_switch_keeps_the_original_closed_batch_snapshot(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = \App\Models\FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id,
            'name' => 'Slot team', 'code' => 'SLOT-TEAM', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $team->id, 'name' => 'slot-team-owner', 'guard_name' => 'web']);
        $role->givePermissionTo('teams.update');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $team, $role->id);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-12-01',
            'period_end' => '2026-12-31', 'currency' => 'VND', 'status' => 'closed']);
        $preview = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class)->create($team->fresh(), $owner, 'America/Los_Angeles');
        $result = app(\App\Services\Scopes\TimezoneChangeApplyTeam::class)->confirm($preview['preview_id'], $owner, (string) \Illuminate\Support\Str::uuid());
        $this->assertSame('2026-11-30', $batch->fresh()->period_start->toDateString());
        $this->assertSame(0, (int) DB::table('team_settlement_batches')->where('id', $batch->id)->value('period_slot'));
        $item = DB::table('migration_items')->where('migration_run_id', $result['run_id'])
            ->where('source_table', 'team_settlement_batches')->where('source_key', (string) $batch->id)->first();
        $before = json_decode($item->before_data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, (int) $before['published_snapshot']['batch']['period_slot']);
        $this->assertSame('2026-12-01', substr($before['published_snapshot']['batch']['period_start'], 0, 10));
    }

    public function test_total_budgets_in_different_scopes_have_independent_unique_months(): void
    {
        $owner = User::factory()->create();
        $otherOwner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $other = app(PersonalFinanceScopeService::class)->getOrCreateForUser($otherOwner);
        foreach ([[$scope, $owner], [$other, $otherOwner]] as [$current, $actor]) {
            Budget::create(['finance_scope_id' => $current->id, 'created_by_user_id' => $actor->id,
                'sub_category_id' => null, 'period_start' => '2026-12-01', 'amount' => '100']);
        }
        $this->assertSame(2, DB::table('budgets')->where('category_bucket', 'all')->where('period_month', '2026-12-01')->count());
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'sub_category_id' => null, 'period_start' => '2026-12-15', 'amount' => '100']);
    }
}
