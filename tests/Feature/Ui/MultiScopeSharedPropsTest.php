<?php

namespace Tests\Feature\Ui;

use App\Enums\FinanceScopeType;
use App\Models\Project;
use App\Models\FinanceScopeMember;
use App\Contracts\Auth\PermissionProvider;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MultiScopeSharedPropsTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_workspace_shares_active_scope_and_available_scopes(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($user, ['name' => 'Badminton Team']);
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'CRM Project',
            'code' => 'CRM',
        ]);
        $role = Role::create([
            'finance_scope_id' => $project->finance_scope_id,
            'project_id' => $project->id,
            'name' => 'project-ui-reader',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo('dashboard.view');
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $project->financeScope, $role->id);

        $this->actingAs($user)
            ->get('/personal/finance')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('activeScope.kind', FinanceScopeType::Personal->value)
                ->where('activeScope.name', __('lang.personal_finance'))
                ->where('activeScope.id', fn ($id): bool => is_int($id))
                ->where('activeScope.capabilities', [])
                ->where('availableScopes.active.kind', FinanceScopeType::Personal->value)
                ->has('availableScopes.groups.personal', 1)
                ->where('availableScopes.groups.personal.0.kind', FinanceScopeType::Personal->value)
                ->where('availableScopes.groups.personal.0.href', '/personal/finance')
                ->where('availableScopes.groups.personal.0.isActive', true)
                ->has('availableScopes.groups.teams', 1)
                ->where('availableScopes.groups.teams.0.id', $team->id)
                ->where('availableScopes.groups.teams.0.href', "/teams/{$team->code}")
                ->has('availableScopes.groups.projects', 1)
                ->where('availableScopes.groups.projects.0.id', $project->id)
                ->where('availableScopes.groups.projects.0.parentName', 'Default Organization')
                ->where('availableScopes.groups.projects.0.href', "/projects/{$project->code}")
                ->has('availableScopes.groups.organizations', 0)
                ->has('availableScopes.groups.admin', 0)
                ->where('availableScopes.createActions.organization', '/organizations/create')
                ->where('availableScopes.createActions.team', '/teams'));
    }

    public function test_team_workspace_shares_team_active_scope(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($user, ['name' => 'Badminton Team']);

        $this->actingAs($user)
            ->get("/teams/{$team->code}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('activeScope.kind', FinanceScopeType::Team->value)
                ->where('activeScope.id', $team->id)
                ->where('activeScope.name', 'Badminton Team')
                ->where('availableScopes.active.kind', FinanceScopeType::Team->value)
                ->where('availableScopes.groups.teams.0.isActive', true));
    }

    public function test_project_workspace_shares_project_active_scope_with_parent(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'CRM Project',
            'code' => 'CRM',
        ]);
        $role = Role::create([
            'finance_scope_id' => $project->finance_scope_id,
            'project_id' => $project->id,
            'name' => 'project-ui-reader',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo('dashboard.view');
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $project->financeScope, $role->id);

        $this->actingAs($user)
            ->get("/projects/{$project->code}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('activeScope.kind', FinanceScopeType::Project->value)
                ->where('activeScope.id', $project->finance_scope_id)
                ->where('activeScope.name', 'CRM Project')
                ->where('activeScope.parent.kind', FinanceScopeType::Organization->value)
                ->where('activeScope.parent.name', 'Default Organization')
                ->where('availableScopes.active.kind', FinanceScopeType::Project->value)
                ->where('availableScopes.groups.projects.0.isActive', true));
    }

    public function test_organization_workspace_shares_organization_active_scope(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'org-mapper-ui', 'guard_name' => 'web']);
        $role->givePermissionTo(['projects.view', 'categories.update']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);

        $this->actingAs($user)
            ->get('/organizations/default-organization/category-mappings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('activeScope.kind', FinanceScopeType::Organization->value)
                ->where('activeScope.id', $organization->id)
                ->where('activeScope.name', $organization->name)
                ->where('availableScopes.active.kind', FinanceScopeType::Organization->value)
                ->has('availableScopes.groups.organizations', 1)
                ->where('availableScopes.groups.organizations.0.id', $organization->id)
                ->where('availableScopes.groups.organizations.0.href', "/organizations/default-organization")
                ->where('availableScopes.groups.organizations.0.isActive', true));
    }
}
