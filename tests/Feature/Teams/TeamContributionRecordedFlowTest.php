<?php

namespace Tests\Feature\Teams;

use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationTransactionRole;
use App\Enums\FinanceScopeType;
use App\Enums\TeamContributionEntryMode;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Teams\TeamContributionService;
use App\Services\Teams\TeamContributionSettingService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TeamContributionRecordedFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_recorded_contribution_uses_authorized_active_override_dimensions(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        $account = Account::query()->create([
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Alternate Cash', 'opening_balance' => '0.000', 'type' => 'cash',
            'currency' => 'VND', 'is_active' => true,
        ]);
        $category = Category::query()->create([
            'finance_scope_id' => $team->id, 'name' => 'Alternate Income', 'type' => 'income', 'is_active' => true,
        ]);
        $leaf = SubCategory::query()->create([
            'finance_scope_id' => $team->id, 'category_id' => $category->id,
            'depth' => 0, 'path' => '/', 'name' => 'Alternate Contribution', 'is_active' => true,
        ]);
        Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-owner')->get()->each(
            fn ($role) => RoleCategoryPermission::query()->firstOrCreate([
                'role_id' => $role->id, 'category_id' => $category->id,
            ]),
        );

        $operation = app(TeamContributionService::class)->recordByTeam($owner, $team, [
            'idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
            'amount' => '100', 'contributed_at' => '2026-07-06',
            'team_account_id' => $account->id, 'team_sub_category_id' => $leaf->id,
        ]);

        $transaction = $operation->transactionLinks->sole()->transaction;
        $this->assertSame($account->id, $transaction->account_id);
        $this->assertSame($leaf->id, $transaction->sub_category_id);
    }

    public function test_team_recorded_contribution_rechecks_team_status_before_writing(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        $staleTeam = clone $team;
        $team->update(['status' => 'archived']);
        $key = (string) Str::uuid();

        try {
            app(TeamContributionService::class)->recordByTeam($owner, $staleTeam, [
                'idempotency_key' => $key,
                'contributor_user_id' => $member->id,
                'amount' => '100',
                'contributed_at' => '2026-07-06',
            ]);
            $this->fail('An archived team cannot record a new contribution.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }

        $this->assertDatabaseMissing('finance_operations', ['idempotency_key' => $key]);
    }

    public function test_team_recorded_contribution_rejects_fractional_vnd(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        try {
            app(TeamContributionService::class)->recordByTeam($owner, $team, [
                'idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
                'amount' => '10.5', 'contributed_at' => '2026-07-06',
            ]);
            $this->fail('Fractional VND must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
        $this->assertDatabaseCount('finance_operations', 0);
    }

    public function test_team_recorded_flow_creates_only_confirmed_team_income(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);

        $operation = app(TeamContributionService::class)->recordByTeam($owner, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'contributor_user_id' => $member->id,
            'amount' => '250000.000',
            'contributed_at' => '2026-07-06',
            'note' => 'Đã nhận chuyển khoản ngoài hệ thống',
        ]);

        $this->assertSame(FinanceOperationStatus::Confirmed, $operation->status);
        $this->assertSame($owner->id, $operation->confirmed_by_user_id);
        $this->assertSame(TeamContributionEntryMode::TeamRecorded, $operation->teamContribution->entry_mode);
        $this->assertCount(1, $operation->transactionLinks);

        $link = $operation->transactionLinks->first();
        $this->assertSame(FinanceOperationTransactionRole::TeamInflow, $link->role);
        $this->assertSame($team->id, $link->transaction->finance_scope_id);
        $this->assertSame('income', $link->transaction->type);
        $this->assertSame('settled', $link->transaction->status);
        $this->assertSame('Đã nhận chuyển khoản ngoài hệ thống', $link->transaction->description);

        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseMissing('finance_scopes', [
            'type' => FinanceScopeType::Personal->value,
            'owner_user_id' => $member->id,
        ]);
    }

    public function test_team_recorded_flow_requires_active_contributor(): void
    {
        [$team, $owner] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        $outsider = User::factory()->create(['status' => 'active']);

        $this->expectException(HttpException::class);

        app(TeamContributionService::class)->recordByTeam($owner, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'contributor_user_id' => $outsider->id,
            'amount' => '250000.000',
            'contributed_at' => '2026-07-06',
        ]);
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
        $account = Account::query()->create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Cash',
            'opening_balance' => '0.000',
            'type' => 'cash',
            'currency' => 'VND',
            'is_active' => true,
        ]);
        $category = Category::query()->create([
            'finance_scope_id' => $team->id,
            'name' => 'Contribution Income',
            'type' => 'income',
            'is_active' => true,
        ]);
        $subCategory = SubCategory::query()->create([
            'finance_scope_id' => $team->id,
            'category_id' => $category->id,
            'depth' => 0,
            'path' => '/',
            'name' => 'Member Contribution',
            'is_active' => true,
        ]);

        Role::query()->where('finance_scope_id', $team->id)->get()->each(
            fn ($role) => RoleCategoryPermission::query()->firstOrCreate([
                'role_id' => $role->id, 'category_id' => $category->id,
            ]),
        );

        app(TeamContributionSettingService::class)->update(
            $team,
            $owner,
            $account->id,
            $subCategory->id,
        );
    }
}
