<?php

namespace Tests\Feature\Teams;

use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationTransactionRole;
use App\Enums\TeamContributionEntryMode;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamContribution;
use App\Models\TeamFinanceSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamContributionService;
use App\Services\Teams\TeamContributionSettingService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class TeamContributionMemberFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_contribution_rejects_when_initiator_is_the_only_reviewer(): void
    {
        [$team, $owner] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($owner);
        $key = (string) Str::uuid();

        try {
            app(TeamContributionService::class)->submitFromPersonal($owner, $team, [
                'idempotency_key' => $key,
                'personal_account_id' => $account->id,
                'personal_sub_category_id' => $category->id,
                'amount' => '100',
                'contributed_at' => '2026-07-06',
            ]);
            $this->fail('A contribution requires another eligible reviewer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('team_id', $exception->errors());
        }

        $this->assertDatabaseMissing('finance_operations', ['idempotency_key' => $key]);
    }

    public function test_member_contribution_rejects_different_account_currencies_without_creating_legs(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$personalAccount, $personalExpense] = $this->personalDimensions($member);
        DB::table('accounts')->where('id', $personalAccount->id)->update(['currency' => 'USD']);

        try {
            app(TeamContributionService::class)->submitFromPersonal($member, $team, [
                'idempotency_key' => (string) Str::uuid(),
                'personal_account_id' => $personalAccount->id,
                'personal_sub_category_id' => $personalExpense->id,
                'amount' => '100',
                'contributed_at' => '2026-07-06',
            ]);
            $this->fail('A contribution must not exchange currencies implicitly.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('personal_account_id', $exception->errors());
        }

        $this->assertDatabaseCount('finance_operations', 0);
        $this->assertDatabaseCount('team_contributions', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_member_contribution_rejects_fractional_vnd(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        try {
            app(TeamContributionService::class)->submitFromPersonal($member, $team, [
                'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $account->id,
                'personal_sub_category_id' => $category->id, 'amount' => '100.5', 'contributed_at' => '2026-07-06',
            ]);
            $this->fail('Fractional VND must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
        $this->assertDatabaseCount('finance_operations', 0);
    }

    public function test_member_contribution_rejects_fractional_usd_cent(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        $teamAccountId = TeamFinanceSetting::query()->where('finance_scope_id', $team->id)->value('default_contribution_account_id');
        DB::table('accounts')->whereIn('id', [$account->id, $teamAccountId])->update(['currency' => 'USD']);
        try {
            app(TeamContributionService::class)->submitFromPersonal($member, $team, [
                'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $account->id,
                'personal_sub_category_id' => $category->id, 'amount' => '1.001', 'contributed_at' => '2026-07-06',
            ]);
            $this->fail('Fractions of a USD cent must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
        $this->assertDatabaseCount('finance_operations', 0);
    }

    public function test_member_personal_flow_creates_operation_and_two_transaction_legs_atomically(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$personalAccount, $personalExpense] = $this->personalDimensions($member);

        $operation = app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id,
            'amount' => '500000.000',
            'contributed_at' => '2026-07-06',
            'description' => 'Đóng quỹ tháng 7',
        ]);

        $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->status);
        $this->assertSame(TeamContributionEntryMode::MemberPersonal, $operation->teamContribution->entry_mode);
        $this->assertSame($team->id, $operation->teamContribution->finance_scope_id);
        $this->assertSame($member->id, $operation->teamContribution->contributor_user_id);
        $this->assertSame('500000.000', $operation->teamContribution->amount);

        $links = $operation->transactionLinks->keyBy(fn ($link) => $link->role->value);
        $this->assertCount(2, $links);

        $personalTransaction = $links[FinanceOperationTransactionRole::PersonalOutflow->value]->transaction;
        $teamTransaction = $links[FinanceOperationTransactionRole::TeamInflow->value]->transaction;

        $this->assertSame($personalAccount->finance_scope_id, $personalTransaction->finance_scope_id);
        $this->assertSame('expense', $personalTransaction->type);
        $this->assertSame('settled', $personalTransaction->status);
        $this->assertSame($team->id, $teamTransaction->finance_scope_id);
        $this->assertSame('income', $teamTransaction->type);
        $this->assertSame('pending_confirmation', $teamTransaction->status);
        $this->assertSame('VND', $personalTransaction->currency_snapshot);
        $this->assertSame('VND', $teamTransaction->currency_snapshot);
        $this->assertSame($operation->reference, $personalTransaction->reference);
        $this->assertSame($operation->reference, $teamTransaction->reference);
        $this->assertSame($personalExpense->id, $personalTransaction->sub_category_id);
        $this->assertSame($team->id, $teamTransaction->subCategory->finance_scope_id);
        foreach ([$personalTransaction, $teamTransaction] as $leg) {
            $this->assertNull($leg->global_sub_category_id);
            $this->assertNull($leg->project_sub_category_id);
        }
    }

    public function test_missing_team_settings_creates_no_partial_records(): void
    {
        [$team, , $member] = $this->teamWithMember();
        [$personalAccount, $personalExpense] = $this->personalDimensions($member);

        try {
            app(TeamContributionService::class)->submitFromPersonal($member, $team, [
                'idempotency_key' => (string) Str::uuid(),
                'personal_account_id' => $personalAccount->id,
                'personal_sub_category_id' => $personalExpense->id,
                'amount' => '100.000',
                'contributed_at' => '2026-07-06',
            ]);
            $this->fail('Expected invalid contribution settings.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('finance_operations', 0);
            $this->assertDatabaseCount('team_contributions', 0);
            $this->assertDatabaseCount('finance_operation_transactions', 0);
            $this->assertDatabaseCount('transactions', 0);
        }
    }

    public function test_member_flow_rejects_personal_dimensions_from_another_owner(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        $other = User::factory()->create(['status' => 'active']);
        [$foreignAccount, $foreignExpense] = $this->personalDimensions($other);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $foreignAccount->id,
            'personal_sub_category_id' => $foreignExpense->id,
            'amount' => '100.000',
            'contributed_at' => '2026-07-06',
        ]);
    }

    public function test_member_flow_is_idempotent_and_rejects_same_key_with_different_core_input(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$personalAccount, $personalExpense] = $this->personalDimensions($member);
        $key = (string) Str::uuid();
        $input = [
            'idempotency_key' => $key,
            'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id,
            'amount' => '100.000',
            'contributed_at' => '2026-07-06',
        ];

        $first = app(TeamContributionService::class)->submitFromPersonal($member, $team, $input);
        $second = app(TeamContributionService::class)->submitFromPersonal($member, $team, $input);

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('finance_operations', 1);
        $this->assertDatabaseCount('transactions', 2);

        $this->expectException(ConflictHttpException::class);

        app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            ...$input,
            'amount' => '101.000',
        ]);
    }

    public function test_member_flow_preserves_large_decimal_amount_without_float_precision_loss(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$personalAccount, $personalExpense] = $this->personalDimensions($member);
        $contributionAmounts = [];
        $transactionAmounts = [];
        Event::listen(
            'eloquent.creating: '.TeamContribution::class,
            function (TeamContribution $contribution) use (&$contributionAmounts): void {
                $contributionAmounts[] = $contribution->getAttributes()['amount'];
            },
        );
        Event::listen(
            'eloquent.creating: '.Transaction::class,
            function (Transaction $transaction) use (&$transactionAmounts): void {
                $transactionAmounts[] = $transaction->getAttributes()['amount'];
            },
        );

        app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id,
            'amount' => '900719925474099',
            'contributed_at' => '2026-07-06',
        ]);

        $this->assertSame(['900719925474099.000'], $contributionAmounts);
        $this->assertSame(
            ['900719925474099.000', '900719925474099.000'],
            $transactionAmounts,
        );
    }

    /**
     * @return array{FinanceScope, User, User}
     */
    private function teamWithMember(): array
    {
        $this->seed(PermissionSeeder::class);

        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Contribution Team']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');

        return [$team, $owner, $member];
    }

    private function configureTeamDefaults(FinanceScope $team, User $owner): void
    {
        $account = $this->account($team, $owner);
        $subCategory = $this->subCategory($team, 'income');

        Role::query()->where('finance_scope_id', $team->id)->get()->each(
            fn ($role) => RoleCategoryPermission::query()->firstOrCreate([
                'role_id' => $role->id, 'category_id' => $subCategory->category_id,
            ]),
        );

        app(TeamContributionSettingService::class)->update(
            $team,
            $owner,
            $account->id,
            $subCategory->id,
        );
    }

    /**
     * @return array{Account, SubCategory}
     */
    private function personalDimensions(User $user): array
    {
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);

        return [
            $this->account($scope, $user),
            $this->subCategory($scope, 'expense'),
        ];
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
}
