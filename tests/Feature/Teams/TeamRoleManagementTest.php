<?php

namespace Tests\Feature\Teams;

use App\Models\User;
use App\Services\Teams\TeamRolePermissionService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamRoleManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_role_matrix_lists_only_applicable_report_permissions(): void
    {
        [$owner, $team] = $this->fixture();
        $this->actingAs($owner)->get("/teams/{$team->code}/roles")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('permissionGroups', function ($groups): bool {
                $reports = collect($groups)->firstWhere('key', 'reports');
                return collect($reports['permissions'])->pluck('key')->all() === ['reports.view', 'reports.export'];
            }));
    }

    public function test_edit_preserves_existing_inapplicable_team_report_permission(): void
    {
        [$owner, $team, , $role] = $this->fixture();
        $role->givePermissionTo('reports.categories.view');
        $permissions = $role->fresh()->permissions->pluck('name')->all();
        $this->actingAs($owner)->patchJson("/teams/{$team->code}/roles/{$role->id}", [
            'permissions' => $permissions, 'version' => app(TeamRolePermissionService::class)->version($team, $role),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($role->fresh()->hasPermissionTo('reports.categories.view'));
    }

    public function test_team_role_permission_changes_wait_for_scope_change(): void
    {
        [$owner, $team, , $role] = $this->fixture();
        $service = app(TeamRolePermissionService::class);
        $version = $service->version($team, $role);
        $before = $role->permissions->pluck('name')->sort()->values()->all();
        $revision = (int) $team->fresh()->data_revision;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'team-role-permission-fence',
            'run_type' => 'timezone', 'status' => 'applying', 'rule_version' => '1', 'scope_id' => $team->id,
            'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);

        $this->actingAs($owner)->patchJson("/teams/{$team->code}/roles/{$role->id}", [
            'permissions' => ['teams.view'], 'version' => $version,
        ])->assertStatus(409);
        $this->assertSame($before, $role->fresh()->permissions->pluck('name')->sort()->values()->all());
        $this->assertSame($revision, (int) $team->fresh()->data_revision);
    }

    public function test_reseeding_permissions_does_not_restore_revoked_team_permissions(): void
    {
        [$owner, $team, , $role] = $this->fixture();
        $permissions = $role->permissions->pluck('name')->reject(fn (string $name): bool => $name === 'teams.contributions.create')->values()->all();
        $this->actingAs($owner)->patchJson("/teams/{$team->code}/roles/{$role->id}", [
            'permissions' => $permissions,
            'version' => app(TeamRolePermissionService::class)->version($team, $role),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->seed(PermissionSeeder::class);

        $this->assertFalse($role->fresh()->hasPermissionTo('teams.contributions.create'));
    }

    public function test_all_team_permissions_have_catalog_entries(): void
    {
        $missing = array_diff(app(TeamScopeService::class)->assignablePermissionKeys(), app(\App\Services\Auth\PermissionCatalog::class)->permissionKeys());
        $this->assertSame([], array_values($missing));
    }

    public function test_owner_sees_real_team_roles_and_permission_matrix(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Roles Team']);

        $this->actingAs($owner)->get("/teams/{$team->code}/roles")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Teams/Roles')
                ->where('team.id', $team->id)
                ->has('roles', 4)
                ->has('permissionGroups'));
    }

    public function test_owner_can_change_member_permissions_and_revocation_takes_effect(): void
    {
        [$owner, $team, $member, $role] = $this->fixture();
        $category = \App\Models\Category::create(['finance_scope_id' => $team->id, 'name' => 'Team expense', 'type' => 'expense']);
        \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $this->actingAs($member)->get("/teams/{$team->code}/accounts")->assertOk();
        $version = app(TeamRolePermissionService::class)->version($team, $role);
        $this->actingAs($owner)->patchJson("/teams/{$team->code}/roles/{$role->id}", [
            'permissions' => ['teams.view', 'transactions.view', 'transactions.create'], 'version' => $version,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['teams.view', 'transactions.create', 'transactions.view'], $role->fresh()->permissions->pluck('name')->sort()->values()->all());
        $this->assertDatabaseHas('role_category_permissions', ['role_id' => $role->id, 'category_id' => $category->id]);
        $this->actingAs($member)->get("/teams/{$team->code}/accounts")->assertForbidden();
    }

    public function test_role_owner_and_actor_own_role_cannot_be_edited(): void
    {
        [$owner, $team, , $memberRole] = $this->fixture();
        $ownerRole = app(TeamScopeService::class)->roleForKey($team, 'team-owner');
        $version = app(TeamRolePermissionService::class)->version($team, $ownerRole);
        $this->actingAs($owner)->patchJson("/teams/{$team->code}/roles/{$ownerRole->id}", [
            'permissions' => ['teams.view'], 'version' => $version,
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
        $admin = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $admin, 'team-admin');
        $adminRole = app(TeamScopeService::class)->roleForKey($team, 'team-admin');
        $this->actingAs($admin)->patchJson("/teams/{$team->code}/roles/{$adminRole->id}", [
            'permissions' => ['teams.view'], 'version' => app(TeamRolePermissionService::class)->version($team, $adminRole),
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertTrue($memberRole->fresh()->hasPermissionTo('accounts.view'));
    }

    public function test_stale_cross_team_and_system_permissions_cannot_be_written(): void
    {
        [$owner, $team, , $role] = $this->fixture();
        $other = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Other Team']);
        $otherRole = app(TeamScopeService::class)->roleForKey($other, 'team-member');
        $service = app(TeamRolePermissionService::class);
        $version = $service->version($team, $role);
        $this->actingAs($owner)->patchJson("/teams/{$team->code}/roles/{$otherRole->id}", [
            'permissions' => ['teams.view'], 'version' => $service->version($other, $otherRole),
        ])->assertNotFound();
        $this->patchJson("/teams/{$team->code}/roles/{$role->id}", [
            'permissions' => ['settings.view'], 'version' => $version,
        ])->assertUnprocessable()->assertJsonValidationErrors('permissions.0');
        $this->patchJson("/teams/{$team->code}/roles/{$role->id}", [
            'permissions' => ['teams.view'], 'version' => $version,
        ])->assertRedirect();
        $this->patchJson("/teams/{$team->code}/roles/{$role->id}", [
            'permissions' => ['teams.view', 'accounts.view'], 'version' => $version,
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertSame(['teams.view'], $role->fresh()->permissions->pluck('name')->all());
    }

    public function test_manager_cannot_delegate_a_permission_they_do_not_have(): void
    {
        [$owner, $team, , $role] = $this->fixture();
        $admin = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $admin, 'team-admin');
        $permissions = $role->permissions->pluck('name')->all();
        $this->actingAs($admin)->patchJson("/teams/{$team->code}/roles/{$role->id}", [
            'permissions' => [...$permissions, 'teams.contributions.settings.manage'],
            'version' => app(TeamRolePermissionService::class)->version($team, $role),
        ])->assertUnprocessable()->assertJsonValidationErrors('permissions');
        $this->assertFalse($role->fresh()->hasPermissionTo('teams.contributions.settings.manage'));
    }

    public function test_removed_member_and_archived_team_cannot_modify_roles(): void
    {
        [$owner, $team, $member, $role] = $this->fixture();
        $url = "/teams/{$team->code}/roles/{$role->id}";
        $payload = ['permissions' => ['teams.view'], 'version' => app(TeamRolePermissionService::class)->version($team, $role)];
        $this->actingAs($member)->patchJson($url, $payload)->assertForbidden();
        $admin = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $admin, 'team-admin');
        \App\Models\FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $admin->id)
            ->update(['status' => 'removed']);
        $this->actingAs($admin)->patchJson($url, $payload)->assertNotFound();
        $team->update(['status' => 'archived']);
        $this->actingAs($owner)->patchJson($url, $payload)->assertNotFound();
        $this->assertTrue($role->fresh()->hasPermissionTo('accounts.view'));
    }

    private function fixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $team = $teams->createTeam($owner, ['name' => 'Roles Team']);
        $teams->addAcceptedMember($team, $member, 'team-member');
        return [$owner, $team, $member, $teams->roleForKey($team, 'team-member')];
    }
}
