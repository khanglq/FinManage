<?php

namespace Tests\Feature\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\ScopeAccessService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScopeAccessServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_scope_access_uses_owner_guard(): void
    {
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $scope = FinanceScope::create([
            'type' => FinanceScopeType::Personal,
            'owner_user_id' => $owner->id,
            'created_by_user_id' => $owner->id,
            'name' => 'Personal Finance',
            'status' => 'active',
        ]);

        $service = app(ScopeAccessService::class);

        $this->assertTrue($service->canAccess($owner, $scope));
        $this->assertFalse($service->canAccess($outsider, $scope));
    }

    public function test_project_scope_access_uses_finance_scope_role_assignment(): void
    {
        $user = User::factory()->create();
        $projectA = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ])->refresh();
        $projectB = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'Project B',
            'code' => 'PROJECT-B',
        ])->refresh();
        $role = Role::create([
            'project_id' => $projectA->id,
            'finance_scope_id' => $projectA->finance_scope_id,
            'name' => 'project-a-member',
            'guard_name' => 'web',
        ]);

        DB::table('model_has_roles')->insert([
            'role_id' => $role->id,
            'model_type' => User::class,
            'model_id' => $user->id,
            'project_id' => $projectA->id,
            'finance_scope_id' => $projectA->finance_scope_id,
        ]);
        DB::table('finance_scope_members')->insert(['finance_scope_id' => $projectA->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);

        $service = app(ScopeAccessService::class);

        $this->assertTrue($service->canAccess($user, $projectA->financeScope));
        $this->assertFalse($service->canAccess($user, $projectB->financeScope));
        $this->assertSame(
            [$projectA->finance_scope_id],
            $service->accessibleScopes($user, FinanceScopeType::Project->value)->pluck('id')->all(),
        );
    }

    public function test_system_projects_view_does_not_bypass_project_membership(): void
    {
        $this->seed(PermissionSeeder::class);

        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => User::factory()->create()->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ])->refresh();
        $projectViewer = User::factory()->create();
        $dashboardUser = User::factory()->create();
        $projectViewerRole = Role::create(['name' => 'project-viewer', 'guard_name' => 'web']);
        $projectViewerRole->givePermissionTo('projects.view');
        $dashboardRole = Role::create(['name' => 'dashboard-only', 'guard_name' => 'web']);
        $dashboardRole->givePermissionTo('dashboard.view');

        $projectViewer->assignRole($projectViewerRole);
        $dashboardUser->assignRole($dashboardRole);

        $service = app(ScopeAccessService::class);

        $this->assertFalse($service->canAccess($projectViewer, $project->financeScope));
        $this->assertFalse($service->canAccess($dashboardUser, $project->financeScope));
    }

    public function test_organization_system_bypass_requires_projects_view_permission(): void
    {
        $this->seed(PermissionSeeder::class);

        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $projectViewer = User::factory()->create();
        $dashboardUser = User::factory()->create();
        $projectViewerRole = Role::create(['name' => 'organization-viewer', 'guard_name' => 'web']);
        $projectViewerRole->givePermissionTo('projects.view');
        $dashboardRole = Role::create(['name' => 'dashboard-only-organization', 'guard_name' => 'web']);
        $dashboardRole->givePermissionTo('dashboard.view');

        $projectViewer->assignRole($projectViewerRole);
        $dashboardUser->assignRole($dashboardRole);

        $service = app(ScopeAccessService::class);

        $this->assertTrue($service->canAccess($projectViewer, $organization));
        $this->assertFalse($service->canAccess($dashboardUser, $organization));
        $this->assertSame(
            [$organization->id],
            $service->accessibleScopes($projectViewer, FinanceScopeType::Organization->value)->pluck('id')->all(),
        );
    }
}
