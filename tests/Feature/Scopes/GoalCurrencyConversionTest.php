<?php

namespace Tests\Feature\Scopes;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Goal;
use App\Models\GoalProgressHistory;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Scopes\CurrencyChangeEngine;
use App\Services\Scopes\CurrencyChangePreviewRegistry;
use App\Services\Scopes\CurrencyChangePublisher;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\StandaloneCurrencyChangeEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GoalCurrencyConversionTest extends TestCase
{
    use RefreshDatabase;

    public function test_converts_goal_history_and_proven_legacy_deposit_without_double_counting(): void
    {
        [$owner, $scope, $goal, $history, $budget] = $this->fixture();
        $source = base_path('tests/Fixtures/goal-legacy-deposit-evidence.txt');
        $evidence = [['goal_id' => $goal->id, 'currency' => 'USD', 'legacy_amount' => '3',
            'source' => $source, 'source_sha256' => hash_file('sha256', $source)]];
        $this->app->instance(CurrencyChangeEngine::class, new StandaloneCurrencyChangeEngine());
        $registry = app(CurrencyChangePreviewRegistry::class);
        $blocked = $registry->create($scope, $owner, 'VND', '25000');
        $this->assertContains('goal_legacy_deposit_unverified', $blocked['exceptions']);
        $preview = $registry->create($scope, $owner, 'VND', '25000', $evidence);
        $this->assertSame([], $preview['exceptions']);
        $result = app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'goal-convert');
        $this->assertSame('250000.000', $goal->fresh()->opening_amount);
        $this->assertSame('2500000.000', $goal->fresh()->target_amount);
        $this->assertSame('125000.000', $goal->fresh()->deposit_amount);
        $this->assertSame('50000.000', $history->fresh()->amount);
        $this->assertSame('375000.000', $goal->fresh()->progress_amount);
        $this->assertSame('500000.000', $budget->fresh()->amount);
        $this->assertSame('VND', $budget->fresh()->currency_snapshot);
        $this->assertSame(3, DB::table('migration_items')->where('migration_run_id', $result['run_id'])->count());
        $this->assertSame($result, app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'goal-convert'));
    }

    public function test_goal_deposit_is_rebuilt_from_individually_rounded_history(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => 'USD']);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Small deposits', 'opening_amount' => '0', 'target_amount' => '10', 'deposit_amount' => '0.02']);
        foreach ([1, 2] as $id) {
            GoalProgressHistory::create(['goal_id' => $goal->id, 'actor_user_id' => $owner->id, 'amount' => '0.01',
                'recorded_on' => '2026-12-20', 'idempotency_key' => 'small-deposit-'.$id]);
        }
        $this->app->instance(CurrencyChangeEngine::class, new StandaloneCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'VND', '50');
        $this->assertSame([], $preview['exceptions']);
        app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'rounded-goal');
        $this->assertSame('2.000', $goal->fresh()->deposit_amount);
        $this->assertSame(['1.000', '1.000'], GoalProgressHistory::where('goal_id', $goal->id)->orderBy('id')->pluck('amount')->all());
    }

    public function test_mismatched_evidence_blocks_and_does_not_write(): void
    {
        [$owner, $scope, $goal] = $this->fixture();
        $source = base_path('tests/Fixtures/goal-legacy-deposit-evidence.txt');
        $evidence = [['goal_id' => $goal->id, 'currency' => 'USD', 'legacy_amount' => '4',
            'source' => $source, 'source_sha256' => hash_file('sha256', $source)]];
        $this->app->instance(CurrencyChangeEngine::class, new StandaloneCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'VND', '25000', $evidence);
        $this->assertContains('goal_legacy_deposit_unverified', $preview['exceptions']);
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'bad-goal-proof');
            $this->fail('Unverified goal deposit must block conversion.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame('USD', $scope->fresh()->currency_code);
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'bad-goal-proof']);
        }
    }

    private function fixture(): array
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => 'USD']);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Legacy goal fixture', 'opening_amount' => '10', 'target_amount' => '100', 'deposit_amount' => '5']);
        $history = GoalProgressHistory::create(['goal_id' => $goal->id, 'actor_user_id' => $owner->id,
            'amount' => '2', 'recorded_on' => '2026-12-20', 'idempotency_key' => 'goal-history-1']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Item']);
        $budget = Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-01', 'amount' => '20', 'currency_snapshot' => 'USD']);

        return [$owner, $scope, $goal, $history, $budget];
    }
}
