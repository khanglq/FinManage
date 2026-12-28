<?php

namespace Tests\Feature\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Teams\TeamContributionSettingService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TeamContributionSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_timezone_owner_can_access_scope_settings_without_contribution_settings_permission(): void
    {
        config(['finmanage.timezone_change_enabled' => true]);
        $this->seed(PermissionSeeder::class);
        [$team, $owner] = $this->teamWithOwner();
        app(TeamScopeService::class)->roleForKey($team, 'team-owner')->revokePermissionTo('teams.contributions.settings.manage');
        $this->actingAs($owner)->get("/teams/{$team->code}/settings")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('activeScope.timezoneChangeAvailable', true)
                ->where('canManageContributions', false)->where('accounts', [])->where('subCategories', []));
        $this->putJson("/teams/{$team->code}/contribution-settings", [])->assertForbidden();
    }

    public function test_contribution_settings_wait_for_team_scope_change(): void
    {
        $this->seed(PermissionSeeder::class);
        [$team, $owner] = $this->teamWithOwner();
        $account = $this->account($team, $owner);
        $leaf = $this->subCategory($team, 'income');
        $revision = (int) $team->fresh()->data_revision;
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'team-contribution-setting-fence', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);

        $this->actingAs($owner)->putJson("/teams/{$team->code}/contribution-settings", [
            'default_contribution_account_id' => $account->id,
            'default_contribution_sub_category_id' => $leaf->id,
        ])->assertStatus(409);
        $this->assertDatabaseMissing('team_finance_settings', ['finance_scope_id' => $team->id]);
        $this->assertSame($revision, (int) $team->fresh()->data_revision);
    }

    public function test_settings_manager_can_open_scoped_settings_without_viewing_contributions(): void
    {
        $this->seed(PermissionSeeder::class);
        [$team, $owner] = $this->teamWithOwner();
        $manager = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $manager, 'team-treasurer');
        $role = app(TeamScopeService::class)->roleForKey($team, 'team-treasurer');
        $role->revokePermissionTo('teams.contributions.view');
        $account = $this->account($team, $owner);
        $income = $this->subCategory($team, 'income');
        RoleCategoryPermission::firstOrCreate(['role_id' => $role->id, 'category_id' => $income->category_id]);

        $this->actingAs($manager)->get("/teams/{$team->code}/contributions")->assertForbidden();
        $this->get("/teams/{$team->code}/settings")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Teams/Settings')
                ->where('team.id', $team->id)->has('settings')->has('accounts')->has('subCategories'));
        $this->put("/teams/{$team->code}/contribution-settings", [
            'default_contribution_account_id' => $account->id,
            'default_contribution_sub_category_id' => $income->id,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('team_finance_settings', ['finance_scope_id' => $team->id,
            'default_contribution_account_id' => $account->id, 'default_contribution_sub_category_id' => $income->id]);

        $member = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');
        $this->actingAs($member)->get("/teams/{$team->code}/settings")->assertForbidden();
    }

    public function test_personal_contribution_page_explains_missing_team_configuration_before_reviewers(): void
    {
        $this->seed(PermissionSeeder::class);
        [$team, $owner] = $this->teamWithOwner();
        $member = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');

        $this->actingAs($member)->get('/personal/finance/contributions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('teams.0.id', $team->id)
            ->where('teams.0.is_ready', false)
            ->where('teams.0.needs_setup', true)
            ->where('teams.0.missing_reviewer', false));
    }

    public function test_removed_member_cannot_save_settings_even_if_the_old_role_remains(): void
    {
        $this->seed(PermissionSeeder::class);
        [$team, $owner] = $this->teamWithOwner();
        $treasurer = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $treasurer, 'team-treasurer');
        $account = $this->account($team, $owner);
        $income = $this->subCategory($team, 'income');
        FinanceScopeMember::query()->where('finance_scope_id', $team->id)
            ->where('user_id', $treasurer->id)->update(['status' => 'removed', 'removed_at' => now()]);

        try {
            app(TeamContributionSettingService::class)->update($team, $treasurer, $account->id, $income->id);
            self::fail('A removed member must not update team settings.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseMissing('team_finance_settings', ['finance_scope_id' => $team->id]);
    }

    public function test_direct_review_permission_is_limited_to_the_team_during_the_transaction(): void
    {
        $this->seed(PermissionSeeder::class);
        [$team, $owner] = $this->teamWithOwner();
        [$otherTeam] = $this->teamWithOwner('Other Team');
        $reviewer = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $reviewer, 'team-member');
        app(PermissionProvider::class)->runInScope($team, fn () => $reviewer->givePermissionTo('teams.contributions.confirm'));
        $service = app(TeamContributionSettingService::class);
        $account = $this->account($team, $owner);
        $income = $this->subCategory($team, 'income');
        $service->update($team, $owner, $account->id, $income->id);

        DB::transaction(fn () => self::assertTrue($service->hasIndependentReviewer($team, $owner)));

        DB::table('model_has_permissions')->where('model_type', $reviewer->getMorphClass())
            ->where('model_id', $reviewer->id)->where('finance_scope_id', $team->id)
            ->update(['finance_scope_id' => $otherTeam->id]);
        DB::transaction(fn () => self::assertFalse($service->hasIndependentReviewer($team, $owner)));
    }

    public function test_personal_contribution_page_explains_when_the_only_reviewer_is_the_owner(): void
    {
        $this->seed(PermissionSeeder::class);
        [$team, $owner] = $this->teamWithOwner();
        $account = $this->account($team, $owner);
        $income = $this->subCategory($team, 'income');
        app(TeamContributionSettingService::class)->update($team, $owner, $account->id, $income->id);

        $this->actingAs($owner)->get('/personal/finance/contributions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('teams.0.id', $team->id)
            ->where('teams.0.is_ready', false)
            ->where('teams.0.missing_reviewer', true));

        $reviewer = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $reviewer, 'team-treasurer');
        $this->actingAs($owner)->get('/personal/finance/contributions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('teams.0.id', $team->id)
            ->where('teams.0.is_ready', true)
            ->where('teams.0.missing_reviewer', false));
    }

    public function test_independent_reviewer_must_be_another_active_team_member_with_permission(): void
    {
        $this->seed(PermissionSeeder::class);
        [$team, $owner] = $this->teamWithOwner();
        $service = app(TeamContributionSettingService::class);
        $account = $this->account($team, $owner);
        $income = $this->subCategory($team, 'income');
        $service->update($team, $owner, $account->id, $income->id);

        self::assertFalse($service->hasIndependentReviewer($team, $owner));

        $member = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');
        self::assertFalse($service->hasIndependentReviewer($team, $owner));
        self::assertTrue($service->hasIndependentReviewer($team, $member));

        $reviewer = User::factory()->create(['status' => 'active']);
        $membership = app(TeamScopeService::class)->addAcceptedMember($team, $reviewer, 'team-treasurer');
        self::assertTrue($service->hasIndependentReviewer($team, $owner));

        $reviewer->update(['status' => 'inactive']);
        self::assertFalse($service->hasIndependentReviewer($team, $owner));
        $reviewer->update(['status' => 'active']);
        $membership->update(['status' => 'removed', 'removed_at' => now()]);
        self::assertFalse($service->hasIndependentReviewer($team, $owner));
    }

    public function test_settings_cannot_be_saved_after_team_is_archived_even_with_stale_model(): void
    {
        $this->seed(PermissionSeeder::class);
        [$team, $owner] = $this->teamWithOwner();
        $account = $this->account($team, $owner);
        $subCategory = $this->subCategory($team, 'income');
        $staleTeam = clone $team;
        $team->update(['status' => 'archived']);

        try {
            app(TeamContributionSettingService::class)->update($staleTeam, $owner, $account->id, $subCategory->id);
            self::fail('An archived team must not accept contribution settings.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('team', $exception->errors());
            $this->assertDatabaseMissing('team_finance_settings', ['finance_scope_id' => $team->id]);
        }
    }

    public function test_settings_reject_destinations_archived_after_form_was_opened(): void
    {
        $this->seed(PermissionSeeder::class);
        [$team, $owner] = $this->teamWithOwner();
        $account = $this->account($team, $owner);
        $income = $this->subCategory($team, 'income');
        $service = app(TeamContributionSettingService::class);
        $service->update($team, $owner, $account->id, $income->id);
        $replacement = $this->account($team, $owner);
        $replacement->update(['is_active' => false]);

        try {
            $service->update($team, $owner, $replacement->id, $income->id);
            self::fail('An archived account must not be selected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('default_contribution_account_id', $exception->errors());
        }
        $replacementLeaf = $this->subCategory($team, 'income');
        $replacementLeaf->category()->update(['is_active' => false]);
        try {
            $service->update($team, $owner, $account->id, $replacementLeaf->id);
            self::fail('A leaf of an archived category must not be selected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('default_contribution_sub_category_id', $exception->errors());
        }
        [$otherTeam] = $this->teamWithOwner('Other Parent Team');
        $foreignCategory = $this->subCategory($otherTeam, 'income')->category;
        $foreignParentLeaf = SubCategory::query()->create([
            'finance_scope_id' => $team->id, 'category_id' => $foreignCategory->id,
            'depth' => 0, 'path' => '/', 'name' => 'Cross-scope parent '.uniqid(), 'is_active' => true,
        ]);
        try {
            $service->update($team, $owner, $account->id, $foreignParentLeaf->id);
            self::fail('A leaf whose parent belongs to another team must not be selected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('default_contribution_sub_category_id', $exception->errors());
        }
        $this->assertDatabaseHas('team_finance_settings', ['finance_scope_id' => $team->id,
            'default_contribution_account_id' => $account->id, 'default_contribution_sub_category_id' => $income->id]);
    }

    public function test_owner_can_update_contribution_defaults(): void
    {
        $this->seed(PermissionSeeder::class);

        [$team, $owner] = $this->teamWithOwner();
        $account = $this->account($team, $owner);
        $subCategory = $this->subCategory($team, 'income');

        $this->actingAs($owner)
            ->put("/teams/{$team->code}/contribution-settings", [
                'default_contribution_account_id' => $account->id,
                'default_contribution_sub_category_id' => $subCategory->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('team_finance_settings', [
            'finance_scope_id' => $team->id,
            'default_contribution_account_id' => $account->id,
            'default_contribution_sub_category_id' => $subCategory->id,
            'updated_by_user_id' => $owner->id,
        ]);
    }

    public function test_settings_reject_foreign_inactive_or_expense_dimensions(): void
    {
        $this->seed(PermissionSeeder::class);

        [$team, $owner] = $this->teamWithOwner();
        [$otherTeam] = $this->teamWithOwner('Other Team');
        $validAccount = $this->account($team, $owner);
        $validIncome = $this->subCategory($team, 'income');

        $cases = [
            'foreign account' => [$this->account($otherTeam, $owner)->id, $validIncome->id],
            'inactive account' => [$this->account($team, $owner, false)->id, $validIncome->id],
            'foreign sub category' => [$validAccount->id, $this->subCategory($otherTeam, 'income')->id],
            'expense sub category' => [$validAccount->id, $this->subCategory($team, 'expense')->id],
        ];

        foreach ($cases as $case) {
            [$accountId, $subCategoryId] = $case;

            $this->actingAs($owner)
                ->put("/teams/{$team->code}/contribution-settings", [
                    'default_contribution_account_id' => $accountId,
                    'default_contribution_sub_category_id' => $subCategoryId,
                ])
                ->assertSessionHasErrors();
        }

        $this->assertDatabaseMissing('team_finance_settings', [
            'finance_scope_id' => $team->id,
        ]);
    }

    public function test_member_without_settings_permission_cannot_update_defaults(): void
    {
        $this->seed(PermissionSeeder::class);

        [$team, $owner] = $this->teamWithOwner();
        $member = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');
        $account = $this->account($team, $owner);
        $subCategory = $this->subCategory($team, 'income');

        $this->actingAs($member)
            ->put("/teams/{$team->code}/contribution-settings", [
                'default_contribution_account_id' => $account->id,
                'default_contribution_sub_category_id' => $subCategory->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('team_finance_settings', [
            'finance_scope_id' => $team->id,
        ]);
    }

    /**
     * @return array{FinanceScope, User}
     */
    private function teamWithOwner(string $name = 'Contribution Team'): array
    {
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => $name]);

        return [$team, $owner];
    }

    private function account(FinanceScope $team, User $creator, bool $active = true): Account
    {
        return Account::query()->create([
            'created_by_user_id' => $creator->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Cash '.uniqid(),
            'opening_balance' => '0.000',
            'type' => 'cash',
            'currency' => 'VND',
            'is_active' => $active,
        ]);
    }

    private function subCategory(FinanceScope $team, string $type): SubCategory
    {
        $category = Category::query()->create([
            'finance_scope_id' => $team->id,
            'name' => ucfirst($type).' Category '.uniqid(),
            'type' => $type,
            'is_active' => true,
        ]);

        Role::query()->where('finance_scope_id', $team->id)->get()->each(
            fn ($role) => RoleCategoryPermission::query()->firstOrCreate([
                'role_id' => $role->id, 'category_id' => $category->id,
            ]),
        );

        return SubCategory::query()->create([
            'finance_scope_id' => $team->id,
            'category_id' => $category->id,
            'depth' => 0,
            'path' => '/',
            'name' => ucfirst($type).' Sub '.uniqid(),
            'is_active' => true,
        ]);
    }
}
