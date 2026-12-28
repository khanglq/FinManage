<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Goal;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\ScopeCurrencyBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScopeCurrencyBackfillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Setting::whereNull('user_id')->where('key', 'currency_catalog')->update(['value' => [
            ['code' => 'VND', 'scale' => 0, 'enabled' => true], ['code' => 'USD', 'scale' => 2, 'enabled' => true],
        ]]);
        $application = \App\Models\Setting::firstOrNew(['user_id' => null, 'key' => 'application']);
        $application->value = ['currency' => 'VND'] + ($application->value ?? []);
        $application->save();
    }

    public function test_known_and_empty_scopes_are_backfilled_idempotently_with_audit(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => 'USD']);
        Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Legacy', 'currency' => 'USD', 'opening_balance' => '0']);
        $scope->update(['currency_code' => null]);
        $service = app(ScopeCurrencyBackfill::class);
        $preview = $service->inspect($scope);
        $this->assertSame('USD', $preview['currency']);
        $first = $service->apply($scope, $owner, 'test-known', $preview);
        $this->assertSame('applied', $first['status']);
        $this->assertSame('USD', $scope->fresh()->currency_code);
        $revision = (int) $scope->fresh()->data_revision;
        $this->assertSame($first, $service->apply($scope, $owner, 'test-known', $preview));
        $this->assertSame($revision, (int) $scope->fresh()->data_revision);
        $this->assertSame(1, DB::table('migration_runs')->where('run_key', 'test-known')->count());
        $this->assertDatabaseHas('migration_items', ['source_table' => 'finance_scopes', 'source_key' => (string) $scope->id, 'status' => 'applied']);

        $empty = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        $empty->update(['currency_code' => null]);
        $emptyPreview = $service->inspect($empty);
        $this->assertSame('VND', $emptyPreview['currency']);
        $this->assertSame('applied', $service->apply($empty, $owner, 'test-empty', $emptyPreview)['status']);
    }

    public function test_mixed_and_unlinked_goal_remain_unmodified_and_record_exceptions(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        foreach (['VND', 'USD'] as $currency) {
            $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
                'name' => $currency, 'currency' => 'VND', 'opening_balance' => '0']);
            if ($currency === 'USD') DB::table('accounts')->where('id', $account->id)->update(['currency' => 'USD']);
        }
        $scope->update(['currency_code' => null]);
        $service = app(ScopeCurrencyBackfill::class);
        $preview = $service->inspect($scope);
        $this->assertContains('mixed', $preview['exceptions']);
        $this->assertSame('blocked', $service->apply($scope, $owner, 'test-mixed', $preview)['status']);
        $this->assertNull($scope->fresh()->currency_code);
        $this->assertDatabaseHas('migration_exceptions', ['code' => 'mixed', 'status' => 'open']);

        $other = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        Goal::create(['finance_scope_id' => $other->id, 'created_by_user_id' => $owner->id,
            'name' => 'Unlinked', 'opening_amount' => '0', 'target_amount' => '10', 'deposit_amount' => '0']);
        $other->update(['currency_code' => null]);
        $preview = $service->inspect($other);
        $this->assertContains('unlinked_goal_currency_unknown', $preview['exceptions']);
        $this->assertSame('blocked', $service->apply($other, $owner, 'test-goal', $preview)['status']);
        $this->assertNull($other->fresh()->currency_code);
    }

    public function test_failure_after_audit_rolls_back_scope_and_run_together(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => null]);
        $preview = app(ScopeCurrencyBackfill::class)->inspect($scope);
        DB::statement("CREATE TRIGGER fail_scope_backfill BEFORE UPDATE OF currency_code ON finance_scopes BEGIN SELECT RAISE(ABORT, 'simulated failure'); END");
        try {
            app(ScopeCurrencyBackfill::class)->apply($scope, $owner, 'test-failure', $preview);
            $this->fail('A simulated write failure must roll back the entire run.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'test-failure']);
            $this->assertNull($scope->fresh()->currency_code);
        }
    }

    public function test_personal_pending_team_debt_is_checked_against_the_candidate_currency(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $member = User::factory()->create();
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $scope->update(['currency_code' => null]);
        $team = app(\App\Services\Teams\TeamScopeService::class)->createTeam($owner, ['name' => 'USD team', 'currency' => 'USD']);
        app(\App\Services\Teams\TeamScopeService::class)->addAcceptedMember($team, $member);
        $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'currency' => 'USD', 'opening_balance' => '0']);
        $cat = \App\Models\Category::create(['finance_scope_id' => $team->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $cat->id, 'name' => 'Item']);
        $transaction = \App\Models\Transaction::recordForCurrency('USD', ['finance_scope_id' => $team->id,
            'created_by_user_id' => $owner->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'name' => 'Shared', 'type' => 'expense', 'status' => 'settled', 'amount' => '10',
            'transaction_date' => '2026-12-20']);
        \App\Models\TeamTransactionSplit::create(['finance_scope_id' => $team->id, 'transaction_id' => $transaction->id,
            'member_user_id' => $member->id, 'amount' => '10', 'status' => 'pending', 'created_by_user_id' => $owner->id]);
        $service = app(ScopeCurrencyBackfill::class);
        $preview = $service->inspect($scope);
        $this->assertContains('open_obligation_currency_unverified', $preview['exceptions']);
        $this->assertSame('blocked', $service->apply($scope, $owner, 'test-personal-debt', $preview)['status']);
        $this->assertNull($scope->fresh()->currency_code);
    }

    public function test_team_recorded_contribution_must_match_its_transaction(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create();
        $team = app(\App\Services\Teams\TeamScopeService::class)->createTeam($owner, ['name' => 'Legacy team']);
                $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = \App\Models\Category::create(['finance_scope_id' => $team->id, 'name' => 'Income', 'type' => 'income']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => 'Item']);
        $txn = \App\Models\Transaction::recordForCurrency('VND', ['finance_scope_id' => $team->id,
            'created_by_user_id' => $owner->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'name' => 'Contribution', 'type' => 'income', 'status' => 'settled', 'amount' => '10',
            'transaction_date' => '2026-12-20']);
        $operation = \App\Models\FinanceOperation::create(['type' => 'team_contribution', 'status' => 'confirmed',
            'idempotency_key' => 'fixture-contribution', 'initiated_by_user_id' => $owner->id, 'occurred_at' => now()]);
        \App\Models\FinanceOperationTransaction::create(['finance_operation_id' => $operation->id,
            'transaction_id' => $txn->id, 'role' => 'team_inflow']);
        \App\Models\TeamContribution::create(['finance_scope_id' => $team->id, 'finance_operation_id' => $operation->id,
            'contributor_user_id' => $owner->id, 'entry_mode' => 'team_recorded', 'amount' => '10', 'contributed_at' => '2026-12-20']);
        $team->update(['currency_code' => null]);
        $service = app(ScopeCurrencyBackfill::class);
        $preview = $service->inspect($team);
        $this->assertSame([], $preview['exceptions']);
        $this->assertSame('VND', $preview['currency']);
        DB::table('transactions')->where('id', $txn->id)->update(['amount' => '11']);
        $this->assertContains('contribution_currency_unverified', $service->inspect($team)['exceptions']);
        try {
            $service->apply($team, $owner, 'test-team-stale', $preview);
            $this->fail('The changed linked transaction invalidates the preview.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'test-team-stale']);
        }
    }

    public function test_team_pending_split_is_allowed_only_when_its_currency_reconciles(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $team = app(\App\Services\Teams\TeamScopeService::class)->createTeam($owner, ['name' => 'Debt team']);
        app(\App\Services\Teams\TeamScopeService::class)->addAcceptedMember($team, $member);
                $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        $cat = \App\Models\Category::create(['finance_scope_id' => $team->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $cat->id, 'name' => 'Item']);
        $txn = \App\Models\Transaction::recordForCurrency('VND', ['finance_scope_id' => $team->id,
            'created_by_user_id' => $owner->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'name' => 'Shared', 'type' => 'expense', 'status' => 'settled', 'amount' => '10',
            'transaction_date' => '2026-12-20']);
        \App\Models\TeamTransactionSplit::create(['finance_scope_id' => $team->id, 'transaction_id' => $txn->id,
            'member_user_id' => $member->id, 'amount' => '10', 'status' => 'pending', 'created_by_user_id' => $owner->id]);
        DB::table('team_transaction_splits')->where('transaction_id', $txn->id)->update(['amount' => '8']);
        \App\Models\TeamTransactionSplit::create(['finance_scope_id' => $team->id, 'transaction_id' => $txn->id,
            'member_user_id' => $owner->id, 'amount' => '2', 'status' => 'waived', 'created_by_user_id' => $owner->id]);
        $team->update(['currency_code' => null]);
        $service = app(ScopeCurrencyBackfill::class);
        $this->assertSame([], $service->inspect($team)['exceptions']);
        DB::table('transactions')->where('id', $txn->id)->update(['currency_snapshot' => null]);
        $this->assertContains('team_obligations_require_review', $service->inspect($team)['exceptions']);
    }

    public function test_team_partial_settlement_is_reconciled_across_both_ledgers(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $team = app(\App\Services\Teams\TeamScopeService::class)->createTeam($owner, ['name' => 'Debt reconciliation']);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        app(\App\Services\Teams\TeamScopeService::class)->addAcceptedMember($team, $member);
        $teamAccount = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id, 'name' => 'Team', 'currency' => 'VND']);
        $personalAccount = Account::create(['finance_scope_id' => $personal->id, 'created_by_user_id' => $member->id, 'name' => 'Personal', 'currency' => 'VND']);
        $teamCat = \App\Models\Category::create(['finance_scope_id' => $team->id, 'name' => 'Team category', 'type' => 'expense']);
        $teamLeaf = \App\Models\SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $teamCat->id, 'name' => 'Team leaf']);
        $personalCat = \App\Models\Category::create(['finance_scope_id' => $personal->id, 'name' => 'Personal category', 'type' => 'expense']);
        $personalLeaf = \App\Models\SubCategory::create(['finance_scope_id' => $personal->id, 'category_id' => $personalCat->id, 'name' => 'Personal leaf']);
        $base = ['name' => 'Fact', 'status' => 'settled', 'transaction_date' => '2026-12-20'];
        $splitTxn = \App\Models\Transaction::recordForCurrency('VND', $base + ['finance_scope_id' => $team->id,
            'created_by_user_id' => $owner->id, 'account_id' => $teamAccount->id, 'sub_category_id' => $teamLeaf->id, 'type' => 'expense', 'amount' => '10']);
        $teamTxn = \App\Models\Transaction::recordForCurrency('VND', $base + ['finance_scope_id' => $team->id,
            'created_by_user_id' => $owner->id, 'account_id' => $teamAccount->id, 'sub_category_id' => $teamLeaf->id, 'type' => 'income', 'amount' => '4']);
        $personalTxn = \App\Models\Transaction::recordForCurrency('VND', $base + ['finance_scope_id' => $personal->id,
            'created_by_user_id' => $member->id, 'account_id' => $personalAccount->id, 'sub_category_id' => $personalLeaf->id, 'type' => 'expense', 'amount' => '4']);
        $batch = DB::table('team_settlement_batches')->insertGetId(['finance_scope_id' => $team->id,
            'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'status' => 'settling', 'currency' => 'VND']);
        $settlement = DB::table('team_member_settlements')->insertGetId(['finance_scope_id' => $team->id, 'batch_id' => $batch,
            'member_user_id' => $member->id, 'amount_due' => '10', 'amount_paid' => '4', 'status' => 'partial']);
        \App\Models\TeamTransactionSplit::create(['finance_scope_id' => $team->id, 'transaction_id' => $splitTxn->id,
            'member_user_id' => $member->id, 'team_member_settlement_id' => $settlement, 'amount' => '10', 'status' => 'included', 'created_by_user_id' => $owner->id]);
        $operation = \App\Models\FinanceOperation::create(['type' => 'team_settlement_payment', 'status' => 'confirmed',
            'idempotency_key' => 'fixture-settlement', 'initiated_by_user_id' => $member->id, 'occurred_at' => now()]);
        foreach ([['team_inflow', $teamTxn], ['personal_outflow', $personalTxn]] as [$role, $txn]) {
            \App\Models\FinanceOperationTransaction::create(['finance_operation_id' => $operation->id, 'transaction_id' => $txn->id, 'role' => $role]);
        }
        DB::table('team_settlement_payments')->insert(['finance_scope_id' => $team->id, 'settlement_id' => $settlement,
            'finance_operation_id' => $operation->id, 'member_user_id' => $member->id, 'amount' => '4', 'status' => 'confirmed',
            'team_payment_transaction_id' => $teamTxn->id, 'personal_transaction_id' => $personalTxn->id, 'initiated_by_user_id' => $member->id]);
        $team->update(['currency_code' => null]);
        $service = app(ScopeCurrencyBackfill::class);
        $preview = $service->inspect($team);
        $this->assertSame([], $preview['exceptions']);
        DB::table('transactions')->where('id', $personalTxn->id)->update(['currency_snapshot' => 'USD']);
        $this->assertContains('team_obligations_require_review', $service->inspect($team)['exceptions']);
        $this->assertSame('blocked', $service->apply($team, $owner, 'test-unreconciled-payment', $service->inspect($team))['status']);
        $this->assertNull($team->fresh()->currency_code);
    }

    public function test_empty_scope_does_not_use_a_disabled_default(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => null]);
        DB::table('settings')->where('key', 'currency_catalog')->update(['value' => json_encode([
            ['code' => 'VND', 'scale' => 0, 'enabled' => false], ['code' => 'USD', 'scale' => 2, 'enabled' => true],
        ])]);
        $service = app(ScopeCurrencyBackfill::class);
        $preview = $service->inspect($scope);
        $this->assertContains('invalid_default_currency', $preview['exceptions']);
        $this->assertSame('blocked', $service->apply($scope, $owner, 'test-invalid-default', $preview)['status']);
        $this->assertNull($scope->fresh()->currency_code);
    }

    public function test_command_rejects_an_unauthorized_actor_and_applies_an_approved_preview(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => null]);
        $preview = app(ScopeCurrencyBackfill::class)->inspect($scope);
        $args = ['scope' => $scope->id, '--apply' => true, '--actor' => $owner->id,
            '--run-key' => 'test-cli', '--preview' => base64_encode(json_encode($preview))];
        $this->artisan('finmanage:currency:reconcile', $args)->assertFailed();
        $this->assertNull($scope->fresh()->currency_code);
        $owner->givePermissionTo('settings.application.update');
        $this->artisan('finmanage:currency:reconcile', $args)->assertSuccessful();
        $this->assertSame('VND', $scope->fresh()->currency_code);
        $this->artisan('finmanage:currency:reconcile', $args)->assertSuccessful();
    }

    public function test_goal_evidence_must_match_and_is_recorded_with_the_run(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Documented', 'opening_amount' => '0', 'target_amount' => '100', 'deposit_amount' => '5']);
        $scope->update(['currency_code' => null]);
        $service = app(ScopeCurrencyBackfill::class);
        $blocked = $service->inspect($scope);
        $this->assertSame('blocked', $service->apply($scope, $owner, 'test-goal-before-proof', $blocked)['status']);
        $evidence = [['goal_id' => $goal->id, 'name' => 'Documented', 'opening_amount' => '0',
            'target_amount' => '100', 'deposit_amount' => '5', 'currency' => 'VND',
            'source' => 'test evidence', 'source_sha256' => str_repeat('a', 64)]];
        $service = app(ScopeCurrencyBackfill::class);
        $wrong = $evidence;
        $wrong[0]['target_amount'] = '101';
        $this->assertContains('unlinked_goal_currency_unknown', $service->inspect($scope, $wrong)['exceptions']);
        $preview = $service->inspect($scope, $evidence);
        $this->assertSame([], $preview['exceptions']);
        $this->assertSame('VND', $preview['currency']);
        $this->assertSame('applied', $service->apply($scope, $owner, 'test-goal-evidence', $preview)['status']);
        $this->assertDatabaseHas('migration_runs', ['run_key' => 'test-goal-evidence']);
        $run = DB::table('migration_runs')->where('run_key', 'test-goal-evidence')->first();
        $this->assertEquals($evidence, json_decode($run->options, true)['goal_evidence']);
        $this->assertDatabaseHas('migration_exceptions', ['code' => 'unlinked_goal_currency_unknown',
            'status' => 'resolved', 'resolved_by_user_id' => $owner->id]);
    }

    public function test_stale_preview_does_not_write_any_audit_or_scope_change(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => null]);
        $service = app(ScopeCurrencyBackfill::class);
        $preview = $service->inspect($scope);
        DB::table('finance_scopes')->where('id', $scope->id)->increment('data_revision');
        try {
            $service->apply($scope, $owner, 'test-stale', $preview);
            $this->fail('A stale preview must not apply.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'test-stale']);
            $this->assertNull($scope->fresh()->currency_code);
        }
    }
}
