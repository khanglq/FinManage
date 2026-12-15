<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceOperation;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamContributionService;
use App\Services\Teams\TeamContributionSettingService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamContributionAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_reseeding_keeps_team_contribution_revocations_and_custom_permissions(): void
    {
        $this->seed(PermissionSeeder::class);

        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Contribution Team']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');

        $role = Role::query()
            ->where('finance_scope_id', $team->id)
            ->where('name', 'team-member')
            ->firstOrFail();
        $role->givePermissionTo('transactions.create');
        $role->revokePermissionTo('teams.contributions.view');
        $role->revokePermissionTo('teams.contributions.create');

        $this->seed(PermissionSeeder::class);

        $role->refresh();

        $this->assertFalse($role->permissions()->where('name', 'teams.contributions.view')->exists());
        $this->assertFalse($role->permissions()->where('name', 'teams.contributions.create')->exists());
        $this->assertTrue($role->permissions()->where('name', 'transactions.create')->exists());
    }

    public function test_team_contribution_payload_does_not_expose_personal_dimensions_or_description(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        $personalScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personalAccount = $this->account($personalScope, $member, 'Private Personal Account');
        $personalExpense = $this->subCategory($personalScope, 'expense', 'Private Personal Category');
        $operation = app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id,
            'amount' => '100.000',
            'contributed_at' => '2026-07-06',
            'description' => 'Private personal description',
        ]);

        $this->actingAs($owner)
            ->get("/teams/{$team->code}/contributions")
            ->assertOk()
            ->assertDontSee('Private Personal Account')
            ->assertDontSee('Private Personal Category')
            ->assertDontSee('Private personal description')
            ->assertInertia(fn (Assert $page): Assert => $page
                ->component('Teams/Contributions/Index')
                ->has('contributions.data', 1, fn (Assert $item): Assert => $item
                    ->where('id', $operation->id)
                    ->has('contributor')
                    ->has('team_account')
                    ->has('team_sub_category')
                    ->missing('personal_transaction')
                    ->missing('personal_account')
                    ->missing('personal_sub_category')
                    ->missing('description')
                    ->etc()
                ));
    }

    public function test_operation_from_another_team_cannot_be_confirmed_through_route_scope(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        $operation = $this->submitMemberContribution($team, $owner, $member);
        $otherTeam = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Other Team']);

        $this->actingAs($owner)
            ->post("/teams/{$otherTeam->code}/contributions/{$operation->id}/confirm")
            ->assertNotFound();
    }

    public function test_owner_can_revoke_member_contribution_visibility(): void
    {
        [$team, , $member] = $this->teamWithMember();
        $role = Role::query()
            ->where('finance_scope_id', $team->id)
            ->where('name', 'team-member')
            ->firstOrFail();
        $role->revokePermissionTo('teams.contributions.view');

        $this->actingAs($member)
            ->get("/teams/{$team->code}/contributions")
            ->assertForbidden();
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
        $account = $this->account($team, $owner, 'Team Contribution Account');
        $income = $this->subCategory($team, 'income', 'Team Contribution Category');

        Role::query()->where('finance_scope_id', $team->id)->get()->each(
            fn ($role) => RoleCategoryPermission::query()->firstOrCreate([
                'role_id' => $role->id, 'category_id' => $income->category_id,
            ]),
        );

        app(TeamContributionSettingService::class)->update($team, $owner, $account->id, $income->id);
    }

    private function submitMemberContribution(
        FinanceScope $team,
        User $owner,
        User $member,
    ): FinanceOperation {
        $this->configureTeamDefaults($team, $owner);
        $personalScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personalAccount = $this->account($personalScope, $member, 'Personal Account');
        $personalExpense = $this->subCategory($personalScope, 'expense', 'Personal Expense');

        return app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id,
            'amount' => '100.000',
            'contributed_at' => '2026-07-06',
        ]);
    }

    private function account(FinanceScope $scope, User $creator, string $name): Account
    {
        return Account::query()->create([
            'created_by_user_id' => $creator->id,
            'finance_scope_id' => $scope->id,
            'name' => $name,
            'opening_balance' => '0.000',
            'type' => 'cash',
            'currency' => 'VND',
            'is_active' => true,
        ]);
    }

    private function subCategory(FinanceScope $scope, string $type, string $name): SubCategory
    {
        $category = Category::query()->create([
            'finance_scope_id' => $scope->id,
            'name' => $name.' Parent',
            'type' => $type,
            'is_active' => true,
        ]);

        return SubCategory::query()->create([
            'finance_scope_id' => $scope->id,
            'category_id' => $category->id,
            'depth' => 0,
            'path' => '/',
            'name' => $name,
            'is_active' => true,
        ]);
    }
}
