<?php

namespace Tests\Feature\Teams;

use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationTransactionRole;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceOperation;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamContributionService;
use App\Services\Teams\TeamContributionSettingService;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamSettlementPaymentService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TeamContributionConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_changing_role_cannot_remove_the_only_independent_contribution_reviewer(): void
    {
        [$team, $owner, $member, $operation] = $this->pendingContribution();
        $teamLeg = Transaction::findOrFail($this->transactionId($operation, FinanceOperationTransactionRole::TeamInflow));
        $categoryId = SubCategory::findOrFail($teamLeg->sub_category_id)->category_id;
        $roles = app(TeamScopeService::class);
        $reviewRole = $roles->roleForKey($team, 'team-admin');
        $memberRole = $roles->roleForKey($team, 'team-member');
        app(\App\Contracts\Auth\PermissionProvider::class)->replaceRole($member, $team, $reviewRole->id);
        RoleCategoryPermission::firstOrCreate(['role_id' => $reviewRole->id, 'category_id' => $categoryId]);
        // The Team owner is the contributor in this scenario and cannot review their own operation.
        DB::table('team_contributions')->where('finance_operation_id', $operation->id)->update(['contributor_user_id' => $owner->id]);
        $membership = FinanceScopeMember::where('finance_scope_id', $team->id)->where('user_id', $member->id)->firstOrFail();
        $service = app(\App\Services\Teams\TeamMemberRoleService::class);
        $version = $service->version($team, $membership);

        try {
            $service->change($owner, $team, $member, $reviewRole->id, $memberRole->id, $version);
            $this->fail('The pending contribution must keep an independent reviewer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('member', $exception->errors());
        }
        $this->assertSame([$reviewRole->id], app(\App\Contracts\Auth\PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team));
        $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->fresh()->status);
    }

    public function test_changing_role_cannot_remove_the_only_independent_payment_reviewer(): void
    {
        [$team, $owner, $member, $existing] = $this->pendingContribution();
        $teamLeg = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::TeamInflow));
        $teams = app(TeamScopeService::class);
        $reviewRole = $teams->roleForKey($team, 'team-admin');
        $memberRole = $teams->roleForKey($team, 'team-member');
        app(\App\Contracts\Auth\PermissionProvider::class)->replaceRole($member, $team, $reviewRole->id);
        $personalScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $personalAccount = $this->account($personalScope, $owner);
        $personalExpense = $this->subCategory($personalScope, 'expense');
        $expenseLeaf = $this->subCategory($team, 'expense');
        $expense = \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $teamLeg->account_id, 'sub_category_id' => $expenseLeaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Owner debt', 'amount' => '100', 'transaction_date' => '2026-07-01']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-07-01',
            'period_end' => '2026-07-31', 'currency' => 'VND', 'status' => 'closed', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $debt = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $owner->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        TeamTransactionSplit::create(['transaction_id' => $expense->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $owner->id, 'team_member_settlement_id' => $debt->id,
            'created_by_user_id' => $owner->id, 'amount' => '100', 'status' => 'included']);
        $payment = app(TeamSettlementPaymentService::class)->submitPayment($debt, '20', $owner, [
            'idempotency_key' => (string) Str::uuid(), 'team_account_id' => $teamLeg->account_id,
            'team_sub_category_id' => $teamLeg->sub_category_id, 'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id, 'paid_at' => '2026-08-02',
            'scope_settings_version' => 0, 'linked_settings_version' => 0,
        ]);
        $membership = FinanceScopeMember::where('finance_scope_id', $team->id)->where('user_id', $member->id)->firstOrFail();
        $service = app(\App\Services\Teams\TeamMemberRoleService::class);
        try {
            $service->change($owner, $team, $member, $reviewRole->id, $memberRole->id, $service->version($team, $membership));
            $this->fail('The pending payment must keep an independent reviewer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('member', $exception->errors());
        }
        $this->assertSame([$reviewRole->id], app(\App\Contracts\Auth\PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team));
        $this->assertSame('pending_confirmation', $payment->fresh()->status);
    }

    public function test_contribution_review_accepts_proven_personal_conversion_and_rejects_tampering(): void
    {
        [$team, $owner, , $operation] = $this->pendingContribution();
        $personal = Transaction::findOrFail($this->transactionId($operation, FinanceOperationTransactionRole::PersonalOutflow));
        $before = ['amount' => (string) $personal->amount, 'currency_snapshot' => 'VND'];
        $after = ['amount' => '4.000', 'currency_snapshot' => 'USD'];
        $run = DB::table('migration_runs')->insertGetId([
            'run_key' => (string) Str::uuid(), 'run_type' => 'currency_change', 'status' => 'published',
            'rule_version' => 'currency-1', 'scope_id' => $personal->finance_scope_id,
            'options' => json_encode(['from' => 'VND', 'to' => 'USD', 'rate' => '0.04']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('migration_items')->insert([
            'migration_run_id' => $run, 'source_table' => 'transactions', 'source_key' => (string) $personal->id,
            'target_table' => 'transactions', 'target_key' => (string) $personal->id,
            'target_scope_key' => (string) $personal->finance_scope_id, 'rule_version' => 'currency-1',
            'source_fingerprint' => app(\App\Services\Scopes\CurrencyAuditFingerprint::class)->for($before),
            'before_data' => json_encode($before), 'after_data' => json_encode($after),
            'status' => 'applied', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('transactions')->where('id', $personal->id)->update($after);
        DB::table('finance_scopes')->where('id', $personal->finance_scope_id)->update(['currency_code' => 'USD']);
        DB::table('accounts')->where('id', $personal->account_id)->update(['currency' => 'USD']);
        $service = app(TeamContributionService::class);
        DB::table('transactions')->where('id', $personal->id)->update(['amount' => '5']);
        try {
            $service->confirm($owner, $team, $operation);
            $this->fail('A changed Personal amount must not pass the audit proof.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('operation', $exception->errors());
        }
        $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->fresh()->status);
        DB::table('transactions')->where('id', $personal->id)->update(['amount' => '4']);
        $this->assertSame(FinanceOperationStatus::Confirmed, $service->confirm($owner, $team, $operation)->status);
        $this->assertSame(FinanceOperationStatus::Confirmed, $service->confirm($owner, $team, $operation)->status);
        $this->assertSame('4.000', $personal->fresh()->amount);
    }

    public function test_personal_contribution_checks_both_scope_versions_for_new_intents_only(): void
    {
        [$team, , $member, $existing] = $this->pendingContribution();
        $transaction = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::PersonalOutflow));
        $personalId = $transaction->finance_scope_id;
        $input = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $transaction->account_id,
            'personal_sub_category_id' => $transaction->sub_category_id, 'amount' => '50', 'contributed_at' => '2026-07-06',
            'scope_settings_version' => 0, 'team_settings_version' => 0];
        $service = app(TeamContributionService::class);
        $first = $service->submitFromPersonal($member, $team, $input);
        foreach ([$personalId, $team->id] as $scopeId) {
            DB::table('finance_scopes')->where('id', $scopeId)->update(['settings_version' => 1]);
            $this->assertSame($first->id, $service->submitFromPersonal($member, $team->fresh(), $input)->id);
            try {
                $service->submitFromPersonal($member, $team->fresh(), [...$input, 'idempotency_key' => (string) Str::uuid()]);
                $this->fail('A stale linked scope must prevent new contributions.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('scope_settings_version', $error->errors());
            }
            $input['scope_settings_version'] = $scopeId === $personalId ? 1 : $input['scope_settings_version'];
        }
        $this->actingAs($member)->get('/personal/finance/contributions')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('teams.0.settings_version', 1));
        $this->actingAs($member)->postJson('/personal/finance/contributions', [
            ...$input, 'idempotency_key' => (string) Str::uuid(), 'team_id' => $team->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $service->submitFromPersonal($member, $team->fresh(), [...$input, 'idempotency_key' => (string) Str::uuid(), 'team_settings_version' => 1]);
        $this->assertDatabaseCount('finance_operations', 3);
    }

    public function test_settlement_payment_checks_both_scope_versions_but_replays(): void
    {
        [$team, $owner, $member, $existing] = $this->pendingContribution();
        $personal = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::PersonalOutflow));
        $teamLeg = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::TeamInflow));
        $expenseLeaf = $this->subCategory($team, 'expense');
        $expense = \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $teamLeg->account_id, 'sub_category_id' => $expenseLeaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Debt', 'amount' => '100', 'transaction_date' => '2026-07-01']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-07-01',
            'period_end' => '2026-07-31', 'currency' => 'VND', 'status' => 'closed', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $debt = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $member->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        TeamTransactionSplit::create(['transaction_id' => $expense->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $member->id, 'team_member_settlement_id' => $debt->id,
            'created_by_user_id' => $owner->id, 'amount' => '100', 'status' => 'included']);
        $input = ['idempotency_key' => (string) Str::uuid(), 'team_account_id' => $teamLeg->account_id,
            'team_sub_category_id' => $teamLeg->sub_category_id, 'personal_account_id' => $personal->account_id,
            'personal_sub_category_id' => $personal->sub_category_id, 'paid_at' => '2026-08-02',
            'scope_settings_version' => 0, 'linked_settings_version' => 0];
        $service = app(TeamSettlementPaymentService::class);
        $first = $service->submitPayment($debt, '20', $member, $input);
        foreach ([$team->id, $personal->finance_scope_id] as $scopeId) {
            DB::table('finance_scopes')->where('id', $scopeId)->update(['settings_version' => 1]);
            $this->assertSame($first->id, $service->submitPayment($debt, '20', $member, $input)->id);
            try {
                $service->submitPayment($debt, '20', $member, [...$input, 'idempotency_key' => (string) Str::uuid()]);
                $this->fail('A stale linked scope must prevent new payments.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('scope_settings_version', $error->errors());
            }
            $input['scope_settings_version'] = 1;
        }
        $this->actingAs($member)->postJson("/teams/{$team->code}/settlements/{$debt->id}/payments", [
            ...$input, 'idempotency_key' => (string) Str::uuid(), 'amount' => '20',
        ])->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $personalInput = [
            'idempotency_key' => (string) Str::uuid(), 'amount' => '20', 'personal_account_id' => $personal->account_id,
            'personal_sub_category_id' => $personal->sub_category_id, 'paid_at' => '2026-08-02',
            'scope_settings_version' => 1, 'linked_settings_version' => 0,
        ];
        $this->actingAs($member)->postJson("/personal/finance/team-payments/{$debt->id}/payments", $personalInput)
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $service->submitPayment($debt, '20', $member, [...$input, 'idempotency_key' => (string) Str::uuid(), 'linked_settings_version' => 1]);
        $this->assertSame(2, $debt->payments()->count());
    }

    public function test_contribution_review_and_submit_replay_wait_for_the_linked_personal_scope(): void
    {
        [$team, $owner, $member, $operation] = $this->pendingContribution();
        $personal = Transaction::findOrFail($this->transactionId($operation, FinanceOperationTransactionRole::PersonalOutflow));
        $input = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $personal->account_id,
            'personal_sub_category_id' => $personal->sub_category_id, 'amount' => '50', 'contributed_at' => '2026-07-06'];
        $service = app(TeamContributionService::class);
        $submitted = $service->submitFromPersonal($member, $team, $input);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'contribution-personal-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $personal->finance_scope_id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $personal->finance_scope_id)->update(['active_change_id' => $run]);
        foreach ([fn () => $service->confirm($owner, $team, $operation),
            fn () => $service->reject($owner, $team, $operation, 'Not received'),
            fn () => $service->submitFromPersonal($member, $team, $input)] as $write) {
            try {
                $write();
                $this->fail('A linked contribution must wait while the personal scope is being converted.');
            } catch (ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->fresh()->status);
            $this->assertSame(FinanceOperationStatus::PendingConfirmation, $submitted->fresh()->status);
        }
    }

    public function test_team_recorded_contribution_replay_waits_while_team_is_changing(): void
    {
        [$team, $owner, $member] = $this->pendingContribution();
        $input = ['idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
            'amount' => '40', 'contributed_at' => '2026-07-06'];
        $service = app(TeamContributionService::class);
        $recorded = $service->recordByTeam($owner, $team, $input);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'contribution-team-replay-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        try {
            $service->recordByTeam($owner, $team, $input);
            $this->fail('Team contribution replay must wait while the team is being converted.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame(FinanceOperationStatus::Confirmed, $recorded->fresh()->status);
    }

    public function test_contribution_replays_do_not_advance_scope_revisions(): void
    {
        [$team, $owner, $member, $existing] = $this->pendingContribution();
        $personal = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::PersonalOutflow));
        $scope = FinanceScope::findOrFail($personal->finance_scope_id);
        $service = app(TeamContributionService::class);
        $input = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $personal->account_id,
            'personal_sub_category_id' => $personal->sub_category_id, 'amount' => '50', 'contributed_at' => '2026-07-06'];
        $operation = $service->submitFromPersonal($member, $team, $input);
        $teamRevision = (int) $team->fresh()->data_revision;
        $personalRevision = (int) $scope->fresh()->data_revision;
        $this->assertSame($operation->id, $service->submitFromPersonal($member, $team, $input)->id);
        $this->assertSame($teamRevision, (int) $team->fresh()->data_revision);
        $this->assertSame($personalRevision, (int) $scope->fresh()->data_revision);
        $service->confirm($owner, $team, $operation);
        $teamRevision = (int) $team->fresh()->data_revision;
        $personalRevision = (int) $scope->fresh()->data_revision;
        $service->confirm($owner, $team, $operation);
        $this->assertSame($teamRevision, (int) $team->fresh()->data_revision);
        $this->assertSame($personalRevision, (int) $scope->fresh()->data_revision);
        $teamInput = ['idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
            'amount' => '40', 'contributed_at' => '2026-07-06'];
        $recorded = $service->recordByTeam($owner, $team, $teamInput);
        $teamRevision = (int) $team->fresh()->data_revision;
        $this->assertSame($recorded->id, $service->recordByTeam($owner, $team, $teamInput)->id);
        $this->assertSame($teamRevision, (int) $team->fresh()->data_revision);
    }

    public function test_personal_contribution_uses_one_instant_in_both_scopes(): void
    {
        [$team, , $member, $existing] = $this->pendingContribution();
        $personal = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::PersonalOutflow));
        $team->update(['business_timezone' => 'America/Los_Angeles']);
        FinanceScope::query()->findOrFail($personal->finance_scope_id)->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $operation = app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $personal->account_id,
            'personal_sub_category_id' => $personal->sub_category_id, 'amount' => '50', 'contributed_at' => '2026-12-17']);
        $personalLeg = Transaction::findOrFail($this->transactionId($operation, FinanceOperationTransactionRole::PersonalOutflow));
        $teamLeg = Transaction::findOrFail($this->transactionId($operation, FinanceOperationTransactionRole::TeamInflow));
        $this->assertSame('2026-12-17', $personalLeg->transaction_date->toDateString());
        $this->assertSame('2026-12-16', $teamLeg->transaction_date->toDateString());
        $this->assertSame('2026-12-16', $operation->teamContribution->contributed_at->toDateString());
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'team_contribution',
            'entity_id' => $operation->teamContribution->id, 'scope_id' => $team->id, 'field_key' => 'contributed_at',
            'instant_utc' => '2026-12-16 17:00:00.000000', 'origin_zone' => 'Asia/Ho_Chi_Minh']);
        foreach ([$personalLeg, $teamLeg] as $leg) {
            $this->assertSame('2026-12-16 17:00:00.000000', $leg->transactionDateAnchor->getRawOriginal('instant_utc'));
            $this->assertSame('Asia/Ho_Chi_Minh', $leg->transactionDateAnchor->origin_zone);
        }
        $this->assertSame('2026-12-16 17:00:00', $operation->occurred_at->format('Y-m-d H:i:s'));
        $this->actingAs($member)->get('/personal/finance/contributions')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('contributions.data.0.id', $operation->id)
            ->where('contributions.data.0.contributed_at', '2026-12-17'));
    }

    public function test_personal_list_projects_team_recorded_contribution_even_without_a_personal_leg(): void
    {
        [$team, $owner, $member, $existing] = $this->pendingContribution();
        $personal = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::PersonalOutflow));
        $team->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        FinanceScope::query()->findOrFail($personal->finance_scope_id)->update(['business_timezone' => 'America/Los_Angeles']);
        $operation = app(TeamContributionService::class)->recordByTeam($owner, $team, [
            'idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
            'amount' => '40', 'contributed_at' => '2026-12-17']);
        $this->assertCount(1, $operation->transactionLinks);
        $this->actingAs($member)->get('/personal/finance/contributions')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('contributions.data.0.id', $operation->id)
            ->where('contributions.data.0.contributed_at', '2026-12-16'));
    }

    public function test_review_blocks_inconsistent_personal_leg_for_both_decisions(): void
    {
        [$team, $owner, , $operation] = $this->pendingContribution();
        $personalId = $this->transactionId($operation, FinanceOperationTransactionRole::PersonalOutflow);
        DB::table('transactions')->where('id', $personalId)->update(['amount' => '101.000']);
        $service = app(TeamContributionService::class);
        foreach (['confirm', 'reject'] as $decision) {
            try {
                $decision === 'confirm' ? $service->confirm($owner, $team, $operation) : $service->reject($owner, $team, $operation, 'Sai số tiền');
                $this->fail('Inconsistent legs must not be reviewed.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('operation', $error->errors());
            }
            $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->fresh()->status);
        }
    }

    public function test_review_replays_same_rejection_but_conflicts_on_another_intent(): void
    {
        [$team, $owner, , $operation] = $this->pendingContribution();
        $service = app(TeamContributionService::class);
        $first = $service->reject($owner, $team, $operation, ' Chưa nhận được tiền ');
        $again = $service->reject($owner, $team, $operation, 'Chưa nhận được tiền');
        $this->assertSame($first->id, $again->id);
        $this->assertSame('Chưa nhận được tiền', $again->rejection_reason);
        foreach (['confirm', 'different_reason'] as $decision) {
            try {
                $decision === 'confirm' ? $service->confirm($owner, $team, $operation) : $service->reject($owner, $team, $operation, 'Lý do khác');
                $this->fail('A different review intent must conflict.');
            } catch (ConflictHttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
    }

    public function test_review_replays_same_confirmation_without_a_second_effect(): void
    {
        [$team, $owner, , $operation] = $this->pendingContribution();
        $service = app(TeamContributionService::class);
        $first = $service->confirm($owner, $team, $operation);
        $again = $service->confirm($owner, $team, $operation);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(FinanceOperationStatus::Confirmed, $again->status);
        $this->assertSame('settled', Transaction::findOrFail($this->transactionId($again, FinanceOperationTransactionRole::TeamInflow))->status);
    }

    public function test_contribution_replay_rejects_a_changed_description(): void
    {
        [$team, , $member, $existing] = $this->pendingContribution();
        $personal = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::PersonalOutflow));
        $input = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $personal->account_id,
            'personal_sub_category_id' => $personal->sub_category_id, 'amount' => '50',
            'contributed_at' => '2026-07-06', 'description' => 'Original intent'];
        $service = app(TeamContributionService::class);
        $first = $service->submitFromPersonal($member, $team, $input);
        $again = $service->submitFromPersonal($member, $team, $input);
        $this->assertSame($first->id, $again->id);
        try {
            $service->submitFromPersonal($member, $team, [...$input, 'description' => 'Changed intent']);
            $this->fail('A replay with a changed description must conflict.');
        } catch (ConflictHttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
    }

    public function test_team_recorded_contribution_replays_with_one_team_leg_and_conflicts_on_changed_note(): void
    {
        [$team, $owner, $member] = $this->pendingContribution();
        $input = ['idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
            'amount' => '40', 'contributed_at' => '2026-07-06', 'note' => 'Cash received'];
        $service = app(TeamContributionService::class);
        $first = $service->recordByTeam($owner, $team, $input);
        $again = $service->recordByTeam($owner, $team, $input);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(FinanceOperationStatus::Confirmed, $first->status);
        $this->assertCount(1, $first->transactionLinks);
        $this->assertSame(FinanceOperationTransactionRole::TeamInflow, $first->transactionLinks->sole()->role);
        $this->assertSame('settled', $first->transactionLinks->sole()->transaction->status);
        $this->assertSame('2026-07-05 17:00:00', $first->occurred_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'team_contribution',
            'entity_id' => $first->teamContribution->id, 'field_key' => 'contributed_at',
            'instant_utc' => '2026-07-05 17:00:00.000000']);
        try {
            $service->recordByTeam($owner, $team, [...$input, 'note' => 'Different cash note']);
            $this->fail('A replay with a changed note must conflict.');
        } catch (ConflictHttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
    }

    public function test_same_public_key_can_submit_payment_and_contribution_as_distinct_intents(): void
    {
        [$team, $owner, $member, $existing] = $this->pendingContribution();
        $personal = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::PersonalOutflow));
        $teamInflow = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::TeamInflow));
        $expenseLeaf = $this->subCategory($team, 'expense');
        $expense = \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $teamInflow->account_id, 'sub_category_id' => $expenseLeaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Debt source', 'amount' => '100', 'transaction_date' => '2026-07-01']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-07-01',
            'period_end' => '2026-07-31', 'currency' => 'VND', 'status' => 'closed', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $debt = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $member->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        TeamTransactionSplit::create(['transaction_id' => $expense->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $member->id, 'team_member_settlement_id' => $debt->id,
            'created_by_user_id' => $owner->id, 'amount' => '100', 'status' => 'included']);
        $key = (string) Str::uuid();
        $payment = app(TeamSettlementPaymentService::class)->submitPayment($debt, '40', $member, [
            'idempotency_key' => $key, 'team_account_id' => $teamInflow->account_id, 'team_sub_category_id' => $teamInflow->sub_category_id,
            'personal_account_id' => $personal->account_id, 'personal_sub_category_id' => $personal->sub_category_id, 'paid_at' => '2026-08-02']);
        $contribution = app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => $key, 'personal_account_id' => $personal->account_id, 'personal_sub_category_id' => $personal->sub_category_id,
            'amount' => '50', 'contributed_at' => '2026-08-02']);
        $this->assertNotSame($payment->finance_operation_id, $contribution->id);
        $this->assertCount(2, $payment->operation->transactionLinks);
        $this->assertCount(2, $contribution->transactionLinks);
        $this->assertSame('0.000', $debt->fresh()->amount_paid);
        $this->assertSame(1, $debt->payments()->count());
    }

    public function test_replay_keeps_original_destinations_after_team_defaults_change(): void
    {
        [$team, $owner, $member, $existing] = $this->pendingContribution();
        $personal = Transaction::findOrFail($this->transactionId($existing, FinanceOperationTransactionRole::PersonalOutflow));
        $service = app(TeamContributionService::class);
        $personalInput = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $personal->account_id,
            'personal_sub_category_id' => $personal->sub_category_id, 'amount' => '50', 'contributed_at' => '2026-07-06'];
        $teamInput = ['idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
            'amount' => '40', 'contributed_at' => '2026-07-06'];
        $personalOperation = $service->submitFromPersonal($member, $team, $personalInput);
        $teamOperation = $service->recordByTeam($owner, $team, $teamInput);
        $oldPersonalLeg = $personalOperation->teamInflowLink->transaction;
        $oldTeamLeg = $teamOperation->teamInflowLink->transaction;
        $newAccount = $this->account($team, $owner);
        $newLeaf = $this->subCategory($team, 'income');
        Role::query()->where('finance_scope_id', $team->id)->get()->each(fn ($role) => RoleCategoryPermission::firstOrCreate([
            'role_id' => $role->id, 'category_id' => $newLeaf->category_id,
        ]));
        app(TeamContributionSettingService::class)->update($team, $owner, $newAccount->id, $newLeaf->id);
        $personalAgain = $service->submitFromPersonal($member, $team, $personalInput);
        $teamAgain = $service->recordByTeam($owner, $team, $teamInput);
        $this->assertSame($personalOperation->id, $personalAgain->id);
        $this->assertSame($teamOperation->id, $teamAgain->id);
        $this->assertSame($oldPersonalLeg->id, $personalAgain->teamInflowLink->transaction_id);
        $this->assertSame($oldTeamLeg->id, $teamAgain->teamInflowLink->transaction_id);
        $this->assertNotSame($newAccount->id, $oldPersonalLeg->account_id);
        $this->assertNotSame($newAccount->id, $oldTeamLeg->account_id);
    }

    public function test_contribution_key_cannot_be_reused_for_another_entry_mode(): void
    {
        [$team, $owner, $member] = $this->pendingContribution();
        $personalScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $account = $this->account($personalScope, $owner);
        $leaf = $this->subCategory($personalScope, 'expense');
        $key = (string) Str::uuid();
        $service = app(TeamContributionService::class);
        $recorded = $service->recordByTeam($owner, $team, ['idempotency_key' => $key, 'contributor_user_id' => $member->id,
            'amount' => '40', 'contributed_at' => '2026-07-06']);
        try {
            $service->submitFromPersonal($owner, $team, ['idempotency_key' => $key, 'personal_account_id' => $account->id,
                'personal_sub_category_id' => $leaf->id, 'amount' => '40', 'contributed_at' => '2026-07-06']);
            $this->fail('The same contribution key cannot represent another entry mode.');
        } catch (ConflictHttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertSame(1, $recorded->transactionLinks()->count());
    }

    public function test_confirm_rejects_legacy_contribution_with_different_currencies(): void
    {
        [$team, $owner, , $operation] = $this->pendingContribution();
        $teamTransactionId = $this->transactionId($operation, FinanceOperationTransactionRole::TeamInflow);
        DB::table('transactions')->where('id', $teamTransactionId)->update(['currency_snapshot' => 'USD']);
        try {
            app(TeamContributionService::class)->confirm($owner, $team, $operation);
            $this->fail('Mismatched currency must not be confirmed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('operation', $exception->errors());
        }
        $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->fresh()->status);
        $this->assertDatabaseHas('transactions', ['id' => $teamTransactionId, 'status' => 'pending_confirmation']);
    }

    public function test_confirm_settles_team_transaction_without_changing_personal_transaction(): void
    {
        [$team, $owner, $member, $operation] = $this->pendingContribution();
        $personalTransactionId = $this->transactionId($operation, FinanceOperationTransactionRole::PersonalOutflow);
        $teamTransactionId = $this->transactionId($operation, FinanceOperationTransactionRole::TeamInflow);

        $confirmed = app(TeamContributionService::class)->confirm($owner, $team, $operation);

        $this->assertSame(FinanceOperationStatus::Confirmed, $confirmed->status);
        $this->assertSame($owner->id, $confirmed->confirmed_by_user_id);
        $this->assertDatabaseHas('transactions', ['id' => $teamTransactionId, 'status' => 'settled']);
        $this->assertDatabaseHas('transactions', ['id' => $personalTransactionId, 'status' => 'settled']);
    }

    public function test_reject_marks_only_team_transaction_rejected_and_keeps_reason(): void
    {
        [$team, $owner, , $operation] = $this->pendingContribution();
        $personalTransactionId = $this->transactionId($operation, FinanceOperationTransactionRole::PersonalOutflow);
        $teamTransactionId = $this->transactionId($operation, FinanceOperationTransactionRole::TeamInflow);

        $rejected = app(TeamContributionService::class)->reject(
            $owner,
            $team,
            $operation,
            'Không tìm thấy khoản tiền vào quỹ',
        );

        $this->assertSame(FinanceOperationStatus::Rejected, $rejected->status);
        $this->assertSame($owner->id, $rejected->rejected_by_user_id);
        $this->assertSame('Không tìm thấy khoản tiền vào quỹ', $rejected->rejection_reason);
        $this->assertDatabaseHas('transactions', ['id' => $teamTransactionId, 'status' => 'rejected']);
        $this->assertDatabaseHas('transactions', ['id' => $personalTransactionId, 'status' => 'settled']);
    }

    public function test_final_operation_cannot_transition_again(): void
    {
        [$team, $owner, , $operation] = $this->pendingContribution();
        app(TeamContributionService::class)->confirm($owner, $team, $operation);

        $this->expectException(ConflictHttpException::class);

        app(TeamContributionService::class)->reject($owner, $team, $operation, 'Late rejection');
    }

    public function test_pending_review_survives_contributor_removal_and_team_inactivation(): void
    {
        [$team, $owner, $member, $operation] = $this->pendingContribution();
        FinanceScopeMember::query()->where('finance_scope_id', $team->id)
            ->where('user_id', $member->id)->update(['status' => 'removed']);
        $team->update(['status' => 'inactive']);

        $confirmed = app(TeamContributionService::class)->confirm($owner, $team->refresh(), $operation);

        $this->assertSame(FinanceOperationStatus::Confirmed, $confirmed->status);
    }

    public function test_member_without_confirm_permission_cannot_confirm(): void
    {
        [$team, , $member, $operation] = $this->pendingContribution();

        $this->expectException(HttpException::class);

        app(TeamContributionService::class)->confirm($member, $team, $operation);
    }

    public function test_removed_reviewer_cannot_confirm_even_when_old_role_remains(): void
    {
        [$team, $owner, , $operation] = $this->pendingContribution();
        FinanceScopeMember::query()->where('finance_scope_id', $team->id)
            ->where('user_id', $owner->id)->update(['status' => 'removed']);

        try {
            app(TeamContributionService::class)->confirm($owner, $team, $operation);
            $this->fail('A removed reviewer must not confirm.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->fresh()->status);
    }

    public function test_removed_reviewer_cannot_reject_even_when_old_role_remains(): void
    {
        [$team, $owner, , $operation] = $this->pendingContribution();
        FinanceScopeMember::query()->where('finance_scope_id', $team->id)
            ->where('user_id', $owner->id)->update(['status' => 'removed']);

        try {
            app(TeamContributionService::class)->reject($owner, $team, $operation, 'Test');
            $this->fail('A removed reviewer must not reject.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->fresh()->status);
    }

    public function test_contributor_with_confirm_permission_cannot_review_own_contribution(): void
    {
        [$team, , $member, $operation] = $this->pendingContribution();
        Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-member')
            ->firstOrFail()->givePermissionTo('teams.contributions.confirm');

        foreach (['confirm', 'reject'] as $decision) {
            try {
                $service = app(TeamContributionService::class);
                $decision === 'confirm'
                    ? $service->confirm($member, $team, $operation)
                    : $service->reject($member, $team, $operation, 'Test');
                $this->fail('A contributor must not review their own contribution.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->fresh()->status);
        }
    }

    public function test_contribution_list_hides_review_actions_from_the_contributor(): void
    {
        [$team, $owner, $member, $operation] = $this->pendingContribution();
        Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-member')
            ->firstOrFail()->givePermissionTo('teams.contributions.confirm');

        $this->actingAs($member)->get("/teams/{$team->code}/contributions")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('contributions.data.0.id', $operation->id)
            ->where('contributions.data.0.can_confirm', false));
        $this->actingAs($owner)->get("/teams/{$team->code}/contributions")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('contributions.data.0.id', $operation->id)
            ->where('contributions.data.0.can_confirm', true));
    }

    public function test_team_contribution_transaction_cannot_be_mutated_through_generic_team_routes(): void
    {
        [$team, $owner, , $operation] = $this->pendingContribution();
        $teamTransaction = Transaction::query()->findOrFail(
            $this->transactionId($operation, FinanceOperationTransactionRole::TeamInflow),
        );

        $payload = [
            'account_id' => $teamTransaction->account_id,
            'sub_category_id' => $teamTransaction->sub_category_id,
            'type' => 'income',
            'name' => 'Mutated contribution',
            'amount' => '999.000',
            'transaction_date' => '2026-07-07',
            'due_date' => null,
            'reference' => $teamTransaction->reference,
            'description' => 'Mutation attempt',
        ];

        $this->actingAs($owner)
            ->put("/teams/{$team->code}/transactions/{$teamTransaction->id}", $payload)
            ->assertSessionHasErrors('transaction');
        $this->actingAs($owner)
            ->delete("/teams/{$team->code}/transactions/{$teamTransaction->id}")
            ->assertSessionHasErrors('transaction');

        $teamTransaction->refresh();
        $this->assertSame('100.000', $teamTransaction->amount);
        $this->assertSame('pending_confirmation', $teamTransaction->status);
        $this->assertNull($teamTransaction->deleted_at);
    }

    public function test_personal_contribution_leg_cannot_be_deleted_through_cashbook(): void
    {
        [, , $member, $operation] = $this->pendingContribution();
        $personalTransaction = Transaction::query()->findOrFail(
            $this->transactionId($operation, FinanceOperationTransactionRole::PersonalOutflow),
        );

        $this->actingAs($member)
            ->delete("/personal/finance/transactions/{$personalTransaction->id}")
            ->assertSessionHasErrors('transaction');

        $this->assertNotSoftDeleted('transactions', ['id' => $personalTransaction->id]);
        $this->assertDatabaseHas('finance_operation_transactions', [
            'finance_operation_id' => $operation->id,
            'transaction_id' => $personalTransaction->id,
        ]);
    }

    public function test_personal_contribution_leg_allows_reclassification_but_not_amount_change(): void
    {
        [, , $member, $operation] = $this->pendingContribution();
        $personalTransaction = Transaction::query()->findOrFail(
            $this->transactionId($operation, FinanceOperationTransactionRole::PersonalOutflow),
        );
        $personalScope = $personalTransaction->financeScope;
        $newAccount = $this->account($personalScope, $member);
        $newCategory = $this->subCategory($personalScope, 'expense');

        $this->actingAs($member)
            ->put("/personal/finance/transactions/{$personalTransaction->id}", [
                'account_id' => $newAccount->id,
                'sub_category_id' => $newCategory->id,
                'type' => 'expense',
                'name' => 'Đóng quỹ đã phân loại lại',
                'amount' => '101.000',
                'transaction_date' => '2026-07-06',
                'due_date' => null,
                'reference' => $personalTransaction->reference,
                'description' => 'Phân loại lại',
            ])
            ->assertSessionHasErrors('transaction');

        $this->actingAs($member)
            ->put("/personal/finance/transactions/{$personalTransaction->id}", [
                'account_id' => $newAccount->id,
                'sub_category_id' => $newCategory->id,
                'type' => 'expense',
                'name' => 'Đóng quỹ đã phân loại lại',
                'amount' => '100.000',
                'transaction_date' => '2026-07-06',
                'due_date' => null,
                'reference' => $personalTransaction->reference,
                'description' => 'Phân loại lại',
            ])
            ->assertRedirect();

        $personalTransaction->refresh();
        $this->assertSame($newAccount->id, $personalTransaction->account_id);
        $this->assertSame($newCategory->id, $personalTransaction->sub_category_id);
        $this->assertSame('100.000', $personalTransaction->amount);
    }

    /**
     * @return array{FinanceScope, User, User, FinanceOperation}
     */
    public function test_personal_contribution_rejects_mixed_team_currency_before_creating_legs(): void
    {
        [$team, $owner, $member, $operation] = $this->pendingContribution();
        $personalTransaction = Transaction::query()->findOrFail($this->transactionId($operation, FinanceOperationTransactionRole::PersonalOutflow));
        $team->update(['currency_code' => null]); // Legacy mixed-currency data.
        \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Wrong USD', 'currency' => 'USD', 'opening_balance' => '0', 'is_active' => true]);
        $before = Transaction::query()->whereIn('finance_scope_id', [$team->id, $personalTransaction->finance_scope_id])->count();
        $key = (string) Str::uuid();
        try {
            app(TeamContributionService::class)->submitFromPersonal($member, $team, [
                'idempotency_key' => $key, 'personal_account_id' => $personalTransaction->account_id,
                'personal_sub_category_id' => $personalTransaction->sub_category_id,
                'amount' => '100', 'contributed_at' => '2026-07-06',
            ]);
            $this->fail('Mixed Team currency must block personal contribution.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('team_id', $error->errors());
        }
        $this->assertDatabaseMissing('finance_operations', ['idempotency_key' => $key]);
        $this->assertSame($before, Transaction::query()->whereIn('finance_scope_id', [$team->id, $personalTransaction->finance_scope_id])->count());
    }

    private function pendingContribution(): array
    {
        $this->seed(PermissionSeeder::class);

        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Contribution Team']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');
        $this->configureTeamDefaults($team, $owner);
        $personalScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personalAccount = $this->account($personalScope, $member);
        $personalExpense = $this->subCategory($personalScope, 'expense');

        $operation = app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id,
            'amount' => '100.000',
            'contributed_at' => '2026-07-06',
        ]);

        return [$team, $owner, $member, $operation];
    }

    private function configureTeamDefaults(FinanceScope $team, User $owner): void
    {
        $account = $this->account($team, $owner);
        $income = $this->subCategory($team, 'income');
        Role::query()->where('finance_scope_id', $team->id)->get()->each(
            fn ($role) => RoleCategoryPermission::query()->firstOrCreate([
                'role_id' => $role->id, 'category_id' => $income->category_id,
            ]),
        );

        app(TeamContributionSettingService::class)->update($team, $owner, $account->id, $income->id);
    }

    private function account(FinanceScope $scope, User $creator): Account
    {
        return Account::query()->create([
            'created_by_user_id' => $creator->id,
            'finance_scope_id' => $scope->id,
            'name' => 'Cash '.uniqid(),
            'opening_balance' => '0.000',
            'type' => 'cash',
            'currency' => 'VND',
            'is_active' => true,
        ]);
    }

    private function subCategory(FinanceScope $scope, string $type): SubCategory
    {
        $category = Category::query()->create([
            'finance_scope_id' => $scope->id,
            'name' => ucfirst($type).' Category '.uniqid(),
            'type' => $type,
            'is_active' => true,
        ]);

        return SubCategory::query()->create([
            'finance_scope_id' => $scope->id,
            'category_id' => $category->id,
            'depth' => 0,
            'path' => '/',
            'name' => ucfirst($type).' Sub '.uniqid(),
            'is_active' => true,
        ]);
    }

    private function transactionId(FinanceOperation $operation, FinanceOperationTransactionRole $role): int
    {
        return (int) $operation->transactionLinks
            ->firstWhere('role', $role)
            ->transaction_id;
    }
}
