<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Category;
use App\Models\Goal;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\TimezoneChangeApplyPersonal;
use App\Services\Scopes\TimezoneChangePreviewRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TimezoneChangeApplyPersonalTest extends TestCase
{
    use RefreshDatabase;

    public function test_automatic_gap_anchor_survives_timezone_change_and_return(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'America/Sao_Paulo']);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Automatic DST goal', 'target_amount' => '100', 'target_date' => '2018-11-04']);
        $stored = DB::table('scope_time_anchors')->where('entity_type', 'goal')->where('entity_id', $goal->id)->first();
        $this->assertSame('auto_local', $stored->source_kind);
        $this->assertSame('2018-11-04 03:00:00.000000', $stored->instant_utc);
        $registry = app(TimezoneChangePreviewRegistry::class);
        $apply = app(TimezoneChangeApplyPersonal::class);
        $preview = $registry->create($scope->fresh(), $owner, 'America/Los_Angeles');
        $apply->confirm($preview['preview_id'], $owner, (string) Str::uuid());
        $this->assertSame('2018-11-03', $goal->fresh()->target_date->toDateString());
        $back = $registry->create($scope->fresh(), $owner, 'America/Sao_Paulo');
        $apply->confirm($back['preview_id'], $owner, (string) Str::uuid());
        $this->assertSame('2018-11-04', $goal->fresh()->target_date->toDateString());
        $this->assertEquals($stored, DB::table('scope_time_anchors')->where('entity_type', 'goal')->where('entity_id', $goal->id)->first());
    }

    public function test_failure_after_publish_write_before_commit_rolls_back_everything(): void
    {
        [$user, $scope, $transaction, $goal] = $this->fixture();
        $anchors = DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray();
        $preview = app(TimezoneChangePreviewRegistry::class)->create($scope, $user, 'America/Los_Angeles');
        $key = (string) Str::uuid();
        $injected = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$injected): void {
            if (! $injected && preg_match('/update [`"]?migration_runs[`"]? set .*status/i', $event->sql)
                && in_array('published', $event->bindings, true)) {
                $injected = true;
                throw new \RuntimeException('test before commit fault');
            }
        });
        try {
            app(TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $user, $key);
            $this->fail('A failure after the publish write but before commit must roll back.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('test before commit fault', $exception->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame(0, (int) $scope->fresh()->settings_version);
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-17', $goal->fresh()->target_date->toDateString());
        $this->assertEquals($anchors, DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
        $this->assertDatabaseCount('migration_items', 0);
    }

    public function test_explicit_dst_resolution_is_preserved_when_changing_timezone_twice(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'America/Sao_Paulo']);
        $anchor = \App\Services\Scopes\LocalDateAnchor::fromExplicit('2018-11-04', 'America/Sao_Paulo', '01:00:00', -7200);
        $goal = Goal::createWithDateAnchor('target_date', $anchor, ['finance_scope_id' => $scope->id,
            'created_by_user_id' => $owner->id, 'name' => 'Resolved DST goal', 'target_amount' => '100', 'target_date' => '2018-11-04']);
        $stored = DB::table('scope_time_anchors')->where('entity_type', 'goal')->where('entity_id', $goal->id)->first();
        $this->assertSame('explicit_local', $stored->source_kind);
        $this->assertSame('2018-11-04 03:00:00.000000', $stored->instant_utc);
        $registry = app(TimezoneChangePreviewRegistry::class);
        $apply = app(TimezoneChangeApplyPersonal::class);
        $preview = $registry->create($scope->fresh(), $owner, 'America/Los_Angeles');
        $apply->confirm($preview['preview_id'], $owner, (string) Str::uuid());
        $this->assertSame('2018-11-03', $goal->fresh()->target_date->toDateString());
        $back = $registry->create($scope->fresh(), $owner, 'America/Sao_Paulo');
        $apply->confirm($back['preview_id'], $owner, (string) Str::uuid());
        $this->assertSame('2018-11-04', $goal->fresh()->target_date->toDateString());
        $this->assertEquals($stored, DB::table('scope_time_anchors')->where('entity_type', 'goal')->where('entity_id', $goal->id)->first());
    }

    public function test_atomic_change_preserves_instants_and_can_be_replayed_and_reversed(): void
    {
        [$user, $scope, $transaction, $goal, $history] = $this->fixture();
        $registry = app(TimezoneChangePreviewRegistry::class);
        $service = app(TimezoneChangeApplyPersonal::class);
        $anchors = DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray();
        $preview = $registry->create($scope, $user, 'America/Los_Angeles');
        $key = (string) Str::uuid();
        $result = $service->confirm($preview['preview_id'], $user, $key);

        $this->assertSame('published', $result['status']);
        $this->assertSame('America/Los_Angeles', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-16', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-17', $transaction->fresh()->due_date->toDateString());
        $this->assertSame('2026-12-16', $goal->fresh()->target_date->toDateString());
        $this->assertSame('2026-12-16', $history->fresh()->recorded_on->toDateString());
        $this->assertEquals($anchors, DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray());
        $this->assertSame(1, (int) $scope->fresh()->settings_version);
        $this->assertSame($result, $service->confirm($preview['preview_id'], $user, $key));
        $this->assertSame(1, DB::table('migration_runs')->where('run_key', $key)->count());
        $items = DB::table('migration_items')->where('migration_run_id', $result['run_id'])->get()->keyBy('source_table');
        $this->assertSame('2026-12-17', json_decode($items['transactions']->before_data, true)['transaction_date']);
        $this->assertSame('2026-12-16', json_decode($items['transactions']->after_data, true)['transaction_date']);
        $revision = (int) $scope->fresh()->data_revision;
        $replayedDeposit = app(\App\Actions\Goals\DepositToGoal::class)->handle($goal, $user, '10', '2026-12-17', 'timezone-test-history');
        $this->assertSame($history->id, $replayedDeposit->id);
        $this->assertSame($revision, (int) $scope->fresh()->data_revision);

        $back = $registry->create($scope->fresh(), $user, 'Asia/Ho_Chi_Minh');
        $service->confirm($back['preview_id'], $user, (string) Str::uuid());
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-18', $transaction->fresh()->due_date->toDateString());
        $this->assertSame('2026-12-17', $goal->fresh()->target_date->toDateString());
        $this->assertSame('2026-12-17', $history->fresh()->recorded_on->toDateString());
        $this->assertSame(2, (int) $scope->fresh()->settings_version);
        $this->assertEquals($anchors, DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray());
    }

    public function test_stale_preview_cannot_apply_or_create_a_run(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $preview = app(TimezoneChangePreviewRegistry::class)->create($scope, $user, 'America/Los_Angeles');
        $transaction->update(['name' => 'Changed after preview']);
        $key = (string) Str::uuid();
        try {
            app(TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $user, $key);
            $this->fail('A stale preview must not apply.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
    }

    public function test_failure_after_first_write_rolls_back_everything(): void
    {
        [$user, $scope, $transaction, $goal] = $this->fixture();
        $preview = app(TimezoneChangePreviewRegistry::class)->create($scope, $user, 'America/Los_Angeles');
        $injected = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$injected): void {
            if (! $injected && preg_match('/update [`"]?goals[`"]? set .*target_date/i', $event->sql)) {
                $injected = true;
                throw new \RuntimeException('test timezone fault');
            }
        });
        $key = (string) Str::uuid();
        try {
            app(TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $user, $key);
            $this->fail('Injected failure must abort the conversion.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('test timezone fault', $exception->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame(0, (int) $scope->fresh()->settings_version);
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-17', $goal->fresh()->target_date->toDateString());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
        $this->assertDatabaseCount('migration_items', 0);
    }

    public function test_personal_change_accepts_an_unchanged_budget_period_without_rewriting_its_anchor(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $budget = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'sub_category_id' => $transaction->sub_category_id, 'period_start' => '2026-12-01', 'amount' => '100']);
        $anchor = DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first();
        $preview = app(TimezoneChangePreviewRegistry::class)->create($scope, $user, 'Asia/Tokyo');

        $result = app(TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $user, (string) Str::uuid());

        $this->assertSame('published', $result['status']);
        $this->assertSame('Asia/Tokyo', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-01', $budget->fresh()->period_start->toDateString());
        $this->assertEquals($anchor, DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first());
        $this->assertSame(0, DB::table('migration_items')->where('migration_run_id', $result['run_id'])->where('source_table', 'budgets')->count());
    }

    public function test_internal_personal_change_projects_budget_month_and_preserves_anchor(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $budget = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'sub_category_id' => $transaction->sub_category_id, 'period_start' => '2026-12-01', 'amount' => '100']);
        $anchor = DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first();
        $preview = app(TimezoneChangePreviewRegistry::class)->create($scope, $user, 'America/Los_Angeles');
        $service = app(TimezoneChangeApplyPersonal::class);
        $result = $service->confirm($preview['preview_id'], $user, (string) Str::uuid());
        $this->assertSame('published', $result['status']);
        $this->assertSame('2026-11-30', $budget->fresh()->period_start->toDateString());
        $this->assertSame('2026-11-01', DB::table('budgets')->where('id', $budget->id)->value('period_month'));
        $this->assertEquals($anchor, DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first());
        $item = DB::table('migration_items')->where('migration_run_id', $result['run_id'])->where('source_table', 'budgets')->first();
        $this->assertSame('2026-12-01', json_decode($item->before_data, true)['period_start']);
        $this->assertSame('2026-11-30', json_decode($item->after_data, true)['period_start']);

        $back = app(TimezoneChangePreviewRegistry::class)->create($scope->fresh(), $user, 'Asia/Ho_Chi_Minh');
        $service->confirm($back['preview_id'], $user, (string) Str::uuid());
        $this->assertSame('2026-12-01', $budget->fresh()->period_start->toDateString());
        $this->assertEquals($anchor, DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first());
    }

    public function test_internal_personal_change_orders_budget_moves_that_temporarily_occupy_target_months(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $attributes = ['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'sub_category_id' => $transaction->sub_category_id, 'amount' => '100'];
        // Create December first so ID order is the unsafe update order.
        $december = \App\Models\Budget::create([...$attributes, 'period_start' => '2026-12-01']);
        $november = \App\Models\Budget::create([...$attributes, 'period_start' => '2026-11-01']);
        $registry = app(TimezoneChangePreviewRegistry::class);
        $service = app(TimezoneChangeApplyPersonal::class);
        $preview = $registry->create($scope, $user, 'America/Los_Angeles');

        $service->confirm($preview['preview_id'], $user, (string) Str::uuid());
        $this->assertSame('2026-11-30', $december->fresh()->period_start->toDateString());
        $this->assertSame('2026-10-31', $november->fresh()->period_start->toDateString());
        $back = $registry->create($scope->fresh(), $user, 'Asia/Ho_Chi_Minh');
        $service->confirm($back['preview_id'], $user, (string) Str::uuid());
        $this->assertSame('2026-12-01', $december->fresh()->period_start->toDateString());
        $this->assertSame('2026-11-01', $november->fresh()->period_start->toDateString());
    }

    public function test_budget_failure_rolls_back_prior_transaction_and_budget_projection(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $budget = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'sub_category_id' => $transaction->sub_category_id, 'period_start' => '2026-12-01', 'amount' => '100']);
        $preview = app(TimezoneChangePreviewRegistry::class)->create($scope, $user, 'America/Los_Angeles');
        $injected = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$injected): void {
            if (! $injected && preg_match('/update [`"]?budgets[`"]? set .*period_start/i', $event->sql)) {
                $injected = true;
                throw new \RuntimeException('test budget timezone fault');
            }
        });
        $key = (string) Str::uuid();
        try {
            app(TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $user, $key);
            $this->fail('A budget failure must roll back the entire change.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('test budget timezone fault', $exception->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-01', $budget->fresh()->period_start->toDateString());
        $this->assertSame('2026-12-01', DB::table('budgets')->where('id', $budget->id)->value('period_month'));
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
        $this->assertDatabaseCount('migration_items', 0);
    }



    public function test_personal_change_respects_the_active_budget_uniqueness_schema(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $budget = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'sub_category_id' => $transaction->sub_category_id, 'period_start' => '2026-12-01', 'amount' => '100']);
        $other = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        $otherBudget = \App\Models\Budget::create(['finance_scope_id' => $other->id, 'created_by_user_id' => $other->owner_user_id,
            'sub_category_id' => $transaction->sub_category_id, 'period_start' => '2026-11-30', 'amount' => '200']);
        $preview = app(TimezoneChangePreviewRegistry::class)->create($scope, $user, 'America/Los_Angeles');
        $key = (string) Str::uuid();
        if (config('finmanage.fresh_period_schema_v2')) {
            $result = app(TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $user, $key);
            $this->assertSame('published', $result['status']);
            $this->assertSame('America/Los_Angeles', $scope->fresh()->business_timezone);
            $this->assertSame('2026-11-30', $budget->fresh()->period_start->toDateString());
            $this->assertSame('2026-11-30', $otherBudget->fresh()->period_start->toDateString());
            $this->assertSame('200.000', $otherBudget->fresh()->amount);
            return;
        }
        try {
            app(TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $user, $key);
            $this->fail('A legacy unique key occupied outside this scope must be rejected before writes.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('preview', $exception->errors());
        }
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-01', $budget->fresh()->period_start->toDateString());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
    }

    public function test_replay_rechecks_actor_and_rejects_a_different_preview(): void
    {
        [$user, $scope] = $this->fixture();
        $registry = app(TimezoneChangePreviewRegistry::class);
        $service = app(TimezoneChangeApplyPersonal::class);
        $preview = $registry->create($scope, $user, 'America/Los_Angeles');
        $key = (string) Str::uuid();
        $service->confirm($preview['preview_id'], $user, $key);
        $otherPreview = $registry->create($scope->fresh(), $user, 'Asia/Ho_Chi_Minh');
        try {
            $service->confirm($otherPreview['preview_id'], $user, $key);
            $this->fail('The same run key must not authorize a different preview.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $user->update(['status' => 'inactive']);
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $service->confirm($preview['preview_id'], $user, $key);
    }

    public function test_internal_personal_change_preserves_linked_team_dates_and_obligations(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $teamOwner = User::factory()->create();
        $team = \App\Models\FinanceScope::create(['type' => 'team', 'owner_user_id' => $teamOwner->id,
            'name' => 'Linked team', 'code' => 'APPLY-LINKED-TEAM', 'status' => 'active',
            'business_timezone' => 'America/Los_Angeles', 'currency_code' => 'VND']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $user->id, 'status' => 'active']);
        $batch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $team->id,
            'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'status' => 'closed']);
        $settlement = \App\Models\TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $user->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $teamOwner->id, 'name' => 'Linked team wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'Linked team category', 'type' => 'income']);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => 'Linked team leaf']);
        $anchor = \App\Services\Scopes\LocalDateAnchor::fromDate('2026-12-17', 'Asia/Ho_Chi_Minh');
        $teamTransaction = Transaction::recordForDateAnchor($anchor, ['finance_scope_id' => $team->id,
            'created_by_user_id' => $teamOwner->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'type' => 'income', 'status' => 'settled', 'name' => 'Linked team leg', 'amount' => '100', 'transaction_date' => '2026-12-16']);
        $operationId = DB::table('finance_operations')->insertGetId(['type' => 'team_contribution', 'status' => 'confirmed',
            'initiated_by_user_id' => $user->id, 'occurred_at' => $anchor->utc(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_operation_transactions')->insert([
            ['finance_operation_id' => $operationId, 'transaction_id' => $transaction->id, 'role' => 'personal_outflow'],
            ['finance_operation_id' => $operationId, 'transaction_id' => $teamTransaction->id, 'role' => 'team_inflow'],
        ]);
        $preview = app(TimezoneChangePreviewRegistry::class)->create($scope, $user, 'America/Los_Angeles');
        $result = app(TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $user, (string) Str::uuid());
        $this->assertSame('published', $result['status']);
        $this->assertSame('America/Los_Angeles', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-16', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-16', $teamTransaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-01', $batch->fresh()->period_start->toDateString());
        $this->assertSame('100.000', $settlement->fresh()->amount_due);
        $this->assertSame('open', $settlement->fresh()->status);
        $this->assertSame(2, DB::table('finance_operation_transactions')->where('finance_operation_id', $operationId)->count());
    }

    private function fixture(): array
    {
        $user = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id, 'name' => 'Personal wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Personal expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Personal leaf']);
        $transaction = Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Timezone transaction', 'amount' => '100', 'transaction_date' => '2026-12-17', 'due_date' => '2026-12-18']);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Timezone goal', 'target_amount' => '100', 'target_date' => '2026-12-17']);
        $history = app(\App\Actions\Goals\DepositToGoal::class)->handle($goal, $user, '10', '2026-12-17', 'timezone-test-history');

        return [$user, $scope, $transaction, $goal, $history];
    }
}
