<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class ScopeWriteFenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_ordinary_writers_reject_budget_and_batch_rows_in_temporary_period_slots(): void
    {
        [$scope] = $this->fixture();
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Slot category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Slot leaf']);
        $budget = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $scope->owner_user_id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-01', 'amount' => '100']);
        $team = \App\Models\FinanceScope::create(['type' => 'team', 'owner_user_id' => $scope->owner_user_id,
            'name' => 'Slot team', 'code' => 'SLOT-TEAM', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        $batch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $team->id,
            'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'status' => 'closed']);
        DB::table('budgets')->where('id', $budget->id)->update(['period_slot' => $budget->id]);
        DB::table('team_settlement_batches')->where('id', $batch->id)->update(['period_slot' => $batch->id]);
        foreach ([[$budget, ['amount' => '200']], [$budget->fresh(), ['amount' => '200']],
            [$batch, ['status' => 'settled']], [$batch->fresh(), ['status' => 'settled']]] as [$model, $values]) {
            try {
                $model->update($values);
                $this->fail('Ordinary writers cannot modify a row in a temporary period slot.');
            } catch (ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        try {
            $budget->fresh()->delete();
            $this->fail('An ordinary deletion cannot modify a row in a temporary slot.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('100.000', $budget->fresh()->amount);
        $this->assertNull($budget->fresh()->deleted_at);
        $this->assertSame('closed', $batch->fresh()->status);
    }

    public function test_read_only_idempotent_result_keeps_revision_but_still_checks_fence(): void
    {
        [$scope] = $this->fixture();
        $baseline = (int) $scope->fresh()->data_revision;
        $result = app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $scope->id],
            fn () => 'replay', didWrite: fn () => false);
        $this->assertSame('replay', $result);
        $this->assertSame($baseline, (int) $scope->fresh()->data_revision);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'noop-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $this->expectException(ConflictHttpException::class);
        app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $scope->id], fn () => 'replay', didWrite: fn () => false);
    }

    public function test_successful_scoped_write_increments_revision_in_the_same_transaction(): void
    {
        [$scope, $account] = $this->fixture();
        $baseline = (int) $scope->fresh()->data_revision;
        app(ScopeWriteFence::class)->run([$scope->id], fn () => DB::table('accounts')->where('id', $account->id)->update(['name' => 'Changed']));
        $this->assertSame('Changed', $account->fresh()->name);
        $this->assertSame($baseline + 1, (int) $scope->fresh()->data_revision);
    }

    public function test_failed_write_rolls_back_data_and_revision(): void
    {
        [$scope, $account] = $this->fixture();
        $baseline = (int) $scope->fresh()->data_revision;
        try {
            app(ScopeWriteFence::class)->run([$scope->id], function () use ($account): void {
                DB::table('accounts')->where('id', $account->id)->update(['name' => 'Must roll back']);
                throw new \RuntimeException('simulated failure');
            });
            $this->fail('Failure must propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('simulated failure', $exception->getMessage());
        }
        $this->assertSame('Fence account', $account->fresh()->name);
        $this->assertSame($baseline, (int) $scope->fresh()->data_revision);
    }

    public function test_fenced_scope_blocks_a_linked_write_but_not_an_independent_scope(): void
    {
        [$blocked] = $this->fixture();
        [$independent, $account] = $this->fixture();
        $baseline = (int) $independent->fresh()->data_revision;
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $blocked->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $blocked->id)->update(['active_change_id' => $run]);
        try {
            app(ScopeWriteFence::class)->run([$independent->id, $blocked->id],
                fn () => DB::table('accounts')->where('id', $account->id)->update(['name' => 'Forbidden']));
            $this->fail('A linked scope under change must block the complete write.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('Fence account', $account->fresh()->name);
        $this->assertSame($baseline, (int) $independent->fresh()->data_revision);
        app(ScopeWriteFence::class)->run([$independent->id], fn () => DB::table('accounts')->where('id', $account->id)->update(['name' => 'Allowed']));
        $this->assertSame('Allowed', $account->fresh()->name);
        $this->assertSame($baseline + 1, (int) $independent->fresh()->data_revision);
    }

    public function test_transaction_writer_increments_revision_and_respects_the_fence(): void
    {
        [$scope, $account] = $this->fixture();
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Fence category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Fence leaf']);
        $baseline = (int) $scope->fresh()->data_revision;
        $transaction = \App\Models\Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $scope->owner_user_id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'name' => 'Fence transaction',
            'type' => 'expense', 'status' => 'settled', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        $this->assertSame($baseline + 1, (int) $scope->fresh()->data_revision);
        $transaction->update(['name' => 'Renamed']);
        $this->assertSame($baseline + 2, (int) $scope->fresh()->data_revision);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'transaction-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        try {
            $transaction->update(['transaction_date' => '2026-12-18']);
            $this->fail('A transaction writer must not cross a scope fence.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame($baseline + 2, (int) $scope->fresh()->data_revision);
        try {
            $transaction->fresh()->delete();
            $this->fail('A transaction must not be deleted while its scope is fenced.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertNull($transaction->fresh()->deleted_at);
    }

    public function test_budget_writer_versions_non_date_changes_and_blocks_delete_during_conversion(): void
    {
        [$scope] = $this->fixture();
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Budget fence category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Budget fence leaf']);
        $baseline = (int) $scope->fresh()->data_revision;
        $budget = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $scope->owner_user_id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-17', 'amount' => '100']);
        $this->assertSame($baseline + 1, (int) $scope->fresh()->data_revision);
        $budget->update(['amount' => '200']);
        $this->assertSame($baseline + 2, (int) $scope->fresh()->data_revision);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'budget-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        try {
            $budget->delete();
            $this->fail('Budget deletion must be fenced.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertNull($budget->fresh()->deleted_at);
        $this->assertSame($baseline + 2, (int) $scope->fresh()->data_revision);
    }

    public function test_clean_model_saves_cannot_bypass_the_fence_via_saving_callbacks(): void
    {
        [$scope, $account] = $this->fixture();
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Callback category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Callback leaf']);
        $budget = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $scope->owner_user_id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-17', 'amount' => '100']);
        DB::table('budgets')->where('id', $budget->id)->update(['scope_key' => 'legacy-key']);
        DB::table('accounts')->where('id', $account->id)->update(['opening_balance' => '100', 'currency_locked_at' => null]);
        $budget = $budget->fresh();
        $account = $account->fresh();
        $baseline = (int) $scope->fresh()->data_revision;
        $budget->save();
        $this->assertSame(\App\Models\Budget::scopeKeyFor(null, $leaf->id), $budget->fresh()->scope_key);
        $this->assertSame($baseline + 1, (int) $scope->fresh()->data_revision);
        $account->save();
        $this->assertNotNull($account->fresh()->currency_locked_at);
        $this->assertSame($baseline + 2, (int) $scope->fresh()->data_revision);
        $account->fresh()->save();
        $budget->fresh()->save();
        $this->assertSame($baseline + 2, (int) $scope->fresh()->data_revision);

        DB::table('budgets')->where('id', $budget->id)->update(['scope_key' => 'legacy-key']);
        DB::table('accounts')->where('id', $account->id)->update(['currency_locked_at' => null]);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'callback-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        foreach ([$budget->fresh(), $account->fresh()] as $model) {
            try {
                $model->save();
                $this->fail('A saving callback must not write through a scope fence.');
            } catch (ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        $this->assertSame('legacy-key', $budget->fresh()->scope_key);
        $this->assertNull($account->fresh()->currency_locked_at);
        $this->assertSame($baseline + 2, (int) $scope->fresh()->data_revision);
    }

    public function test_account_changes_and_deletion_respect_the_scope_fence(): void
    {
        [$scope, $account] = $this->fixture();
        $before = (int) $scope->fresh()->data_revision;
        $account->update(['name' => 'Renamed account']);
        $this->assertSame($before + 1, (int) $scope->fresh()->data_revision);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'account-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        try {
            $account->delete();
            $this->fail('Account deletion must be fenced.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertNull($account->fresh()->deleted_at);
    }

    public function test_personal_subcategory_creation_is_atomic_if_path_finalization_fails(): void
    {
        [$scope] = $this->fixture();
        $user = User::findOrFail($scope->owner_user_id);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Atomic parent', 'type' => 'expense']);
        DB::statement("CREATE TRIGGER fail_p02_subcategory_path BEFORE UPDATE ON sub_categories BEGIN SELECT RAISE(ABORT, 'path failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($user)->post('/personal/finance/sub-categories', ['category_id' => $category->id, 'name' => 'Must roll back']);
            $this->fail('A path error must propagate.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('path failure', $exception->getMessage());
        }
        $this->assertDatabaseMissing('sub_categories', ['finance_scope_id' => $scope->id, 'name' => 'Must roll back']);
    }

    public function test_category_tree_writes_are_blocked_by_the_scope_fence(): void
    {
        [$scope] = $this->fixture();
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Fenced category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Fenced leaf']);
        $baseline = (int) $scope->fresh()->data_revision;
        $leaf->update(['name' => 'Renamed leaf']);
        $this->assertSame($baseline + 1, (int) $scope->fresh()->data_revision);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'category-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        foreach ([$category, $leaf] as $model) {
            try {
                $model->delete();
                $this->fail('Category deletion must be fenced.');
            } catch (ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertNull($model->fresh()->deleted_at);
        }
    }

    private function fixture(): array
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Fence account', 'currency' => 'VND']);
        return [$scope, $account];
    }
}
