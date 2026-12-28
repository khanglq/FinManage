<?php

namespace Tests\Feature\Auth;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminUserMembershipDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_role_and_visible_workspace_roles_are_distinguished_without_personal_leak(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $target = User::factory()->create(['status' => 'active']);
        app(PermissionProvider::class)->runInSystem(fn () => $target->assignRole('user'));
        $first = app(OrganizationScopeService::class)->create($admin, ['name' => 'Visible Org', 'code' => 'VISIBLE-ORG']);
        $second = app(OrganizationScopeService::class)->create($target, ['name' => 'Hidden Org', 'code' => 'HIDDEN-ORG']);
        $hiddenRole = Role::create(['finance_scope_id' => $second->id, 'name' => 'finance-member', 'slug' => 'hidden-finance-member', 'guard_name' => 'web']);
        app(PermissionProvider::class)->assignRole($target, $second, $hiddenRole->id);
        $role = Role::create(['finance_scope_id' => $first->id, 'name' => 'finance-member', 'slug' => 'visible-finance-member', 'guard_name' => 'web']);
        FinanceScopeMember::create(['finance_scope_id' => $first->id, 'user_id' => $target->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($target, $first, $role->id);
        $removed = FinanceScope::create(['type' => 'team', 'name' => 'Removed Team', 'code' => 'REMOVED-TEAM', 'status' => 'active']);
        FinanceScopeMember::create(['finance_scope_id' => $removed->id, 'user_id' => $target->id, 'status' => 'removed']);
        FinanceScopeMember::create(['finance_scope_id' => $removed->id, 'user_id' => $admin->id, 'status' => 'active']);
        $project = FinanceScope::create(['type' => 'project', 'name' => 'Visible Project', 'code' => 'VISIBLE-PROJECT', 'status' => 'active', 'parent_scope_id' => $first->id]);
        FinanceScopeMember::create(['finance_scope_id' => $project->id, 'user_id' => $target->id, 'status' => 'inactive']);
        FinanceScopeMember::create(['finance_scope_id' => $project->id, 'user_id' => $admin->id, 'status' => 'active']);
        $projectViewer = Role::create(['finance_scope_id' => $project->id, 'name' => 'project-reader', 'slug' => 'project-reader-p06', 'guard_name' => 'web']);
        app(PermissionProvider::class)->assignRole($admin, $project, $projectViewer->id);
        $personal = FinanceScope::create(['type' => 'personal', 'name' => 'Private secret', 'code' => 'PRIVATE-SECRET', 'status' => 'active', 'owner_user_id' => $target->id]);
        FinanceScopeMember::create(['finance_scope_id' => $personal->id, 'user_id' => $target->id, 'status' => 'active']);

        $this->actingAs($admin)->get('/settings/users')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('users', function ($users) use ($target, $first, $second, $removed, $project): bool {
                $user = collect($users)->firstWhere('id', $target->id);
                $memberships = collect($user['workspace_memberships'] ?? []);
                return collect($user['system_roles'] ?? [])->contains('name', 'user')
                    && $memberships->contains(fn ($m) => $m['scope_id'] === $first->id && collect($m['roles'])->contains('name', 'finance-member'))
                    && $memberships->contains(fn ($m) => $m['scope_id'] === $removed->id && $m['membership_status'] === 'removed')
                    && $memberships->contains(fn ($m) => $m['scope_id'] === $project->id && $m['membership_status'] === 'inactive')
                    && ! $memberships->contains('scope_id', $second->id)
                    && ! $memberships->contains('type', 'personal');
            }));
    }

    public function test_inactive_viewer_membership_does_not_disclose_scope_or_roles(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $target = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($target, ['name' => 'Private Org', 'code' => 'PRIVATE-ORG-P06']);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $admin->id, 'status' => 'inactive']);
        $this->actingAs($admin)->get('/admin/users')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('users', fn ($users) => ! collect(collect($users)->firstWhere('id', $target->id)['workspace_memberships'] ?? [])
                ->contains('scope_id', $scope->id)));
    }

    public function test_active_organization_or_project_member_without_access_cannot_view_memberships(): void
    {
        $this->seed(PermissionSeeder::class);
        $viewer = User::factory()->create(['status' => 'active']);
        $systemRole = Role::create(['name' => 'limited-admin-p06', 'guard_name' => 'web']);
        $systemRole->givePermissionTo('settings.users.manage');
        app(PermissionProvider::class)->runInSystem(fn () => $viewer->assignRole($systemRole));
        $target = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($target, ['name' => 'No access Org', 'code' => 'NO-ACCESS-P06']);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $viewer->id, 'status' => 'active']);
        $this->actingAs($viewer)->get('/admin/users')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('users', fn ($users) => ! collect(collect($users)->firstWhere('id', $target->id)['workspace_memberships'] ?? [])
                ->contains('scope_id', $scope->id)));
    }
}
