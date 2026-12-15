<?php

namespace Tests\Feature\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_settings_respect_scope_permission_parent_and_stale_state(): void
    {
        $this->seed(PermissionSeeder::class);
        [$project, $manager] = $this->memberWithProject();
        $role = Role::query()->where('finance_scope_id', $project->finance_scope_id)->firstOrFail();
        $role->givePermissionTo('projects.update');
        $url = '/projects/'.$project->code.'/settings';
        $this->actingAs($manager)->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('Projects/Settings')->where('project.name', $project->name)->where('can_edit', true)->has('version'));
        $version = app(\App\Http\Controllers\Projects\ProjectController::class)->settingsVersion($project->fresh());
        $this->patch($url, ['name' => 'Renamed project', 'status' => 'paused', 'version' => $version])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('projects', ['id' => $project->id, 'name' => 'Renamed project', 'status' => 'paused']);
        $this->assertDatabaseHas('finance_scopes', ['id' => $project->finance_scope_id, 'name' => 'Renamed project', 'status' => 'paused']);
        $this->patch($url, ['name' => 'Stale update', 'status' => 'active', 'version' => $version])->assertSessionHasErrors('version');
        $this->assertDatabaseHas('projects', ['id' => $project->id, 'name' => 'Renamed project', 'status' => 'paused']);
        $this->flushSession();
        $project->refresh();
        $version = app(\App\Http\Controllers\Projects\ProjectController::class)->settingsVersion($project);
        $this->patch($url, ['name' => 'Renamed project', 'status' => 'active', 'version' => $version])->assertSessionHasNoErrors();
        foreach (['completed', 'archived', 'active'] as $status) {
            $project->refresh();
            $version = app(\App\Http\Controllers\Projects\ProjectController::class)->settingsVersion($project);
            $this->patch($url, ['name' => 'Renamed project', 'status' => $status, 'version' => $version])->assertSessionHasNoErrors();
            $this->assertDatabaseHas('projects', ['id' => $project->id, 'status' => $status, 'is_active' => $status !== 'archived']);
            $this->assertDatabaseHas('finance_scopes', ['id' => $project->finance_scope_id, 'status' => $status]);
            $this->get($url)->assertOk();
        }
        $project->financeScope->parent->update(['status' => 'archived']);
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('can_edit', false));
        $this->patch($url, ['name' => 'Blocked', 'status' => 'paused', 'version' => $version])->assertNotFound();
        $role->revokePermissionTo('projects.update');
        $this->get($url)->assertForbidden();
        $this->patch($url, ['name' => 'Blocked', 'status' => 'paused', 'version' => $version])->assertForbidden();
    }

    public function test_member_can_open_project_index_with_accessible_projects(): void
    {
        [$project, $user] = $this->memberWithProject();

        $this->actingAs($user)
            ->get('/projects')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Projects/Index')
                ->where('projects.0.id', $project->id)
                ->where('projects.0.name', $project->name));
    }

    public function test_project_creator_can_open_empty_project_index(): void
    {
        $this->seed(PermissionSeeder::class);
        $creator = $this->userWithPermissions(['projects.create']);
        $outsider = User::factory()->create();

        $this->actingAs($creator)
            ->get('/projects')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Projects/Index')
                ->has('projects', 0));

        $this->actingAs($outsider)
            ->get('/projects')
            ->assertNotFound();
    }

    public function test_project_index_filters_search_status_and_archived_projects(): void
    {
        $this->seed(PermissionSeeder::class);
        $manager = $this->userWithPermissions(['projects.view']);
        \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $manager->id,
            'name' => 'Alpha Active',
            'code' => 'ALPHA-ACTIVE',
            'status' => 'active',
        ]);
        \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $manager->id,
            'name' => 'Beta Paused',
            'code' => 'BETA-PAUSED',
            'status' => 'paused',
        ]);
        \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $manager->id,
            'name' => 'Archived Visible',
            'code' => 'ARCHIVED-VISIBLE',
            'status' => 'archived',
            'is_active' => false,
        ]);
        $softDeleted = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $manager->id,
            'name' => 'Archived Deleted',
            'code' => 'ARCHIVED-DELETED',
            'status' => 'archived',
            'is_active' => false,
        ]);
        foreach (Project::query()->get() as $project) {
            FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $manager->id, 'status' => 'active']);
            $role = Role::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id,
                'name' => 'project-list-'.$project->id, 'guard_name' => 'web']);
            app(PermissionProvider::class)->assignRole($manager, $project->financeScope, $role->id);
        }
        $softDeleted->delete();

        $this->actingAs($manager)
            ->get('/projects')
            ->assertInertia(fn ($page) => $page
                ->has('projects', 2)
                ->where('filters.search', '')
                ->where('filters.status', 'current'));

        $this->actingAs($manager)
            ->get('/projects?status=archived&search=Archived')
            ->assertInertia(fn ($page) => $page
                ->has('projects', 2)
                ->where('projects.0.name', 'Archived Deleted')
                ->where('projects.1.name', 'Archived Visible')
                ->where('filters.search', 'Archived')
                ->where('filters.status', 'archived'));

        $this->actingAs($manager)
            ->get('/projects?status=active&search=Alpha')
            ->assertInertia(fn ($page) => $page
                ->has('projects', 1)
                ->where('projects.0.name', 'Alpha Active'));
    }

    public function test_project_bootstrap_roles_use_unique_slugs_per_project(): void
    {
        $this->seed(PermissionSeeder::class);
        $manager = $this->userWithPermissions(['projects.create', 'projects.view']);

        $this->actingAs($manager)
            ->post('/projects', $this->validPayload(['code' => 'PROJECT-A']))
            ->assertRedirect();
        $this->actingAs($manager)
            ->post('/projects', $this->validPayload(['name' => 'Project B', 'code' => 'PROJECT-B']))
            ->assertRedirect();

        $projectIds = Project::query()
            ->whereIn('code', ['PROJECT-A', 'PROJECT-B'])
            ->pluck('id')
            ->all();

        $this->assertCount(2, $projectIds);
        $this->assertSame(2, Role::query()
            ->whereIn('project_id', $projectIds)
            ->where('name', 'project-manager')
            ->distinct('slug')
            ->count('slug'));
    }

    public function test_project_create_update_and_delete_require_permissions(): void
    {
        $this->seed(PermissionSeeder::class);
        $manager = $this->userWithPermissions(['projects.create', 'projects.update', 'projects.delete', 'projects.view']);
        $viewer = $this->userWithPermissions(['projects.view']);

        $this->actingAs($viewer)
            ->post('/projects', $this->validPayload())
            ->assertForbidden();

        $this->actingAs($manager)
            ->post('/projects', $this->validPayload())
            ->assertRedirect();

        $project = Project::where('code', 'PROJECT-A')->firstOrFail();
        $projectRole = Role::query()
            ->where('project_id', $project->id)
            ->where('name', 'project-manager')
            ->firstOrFail();
        $this->assertTrue($projectRole->hasPermissionTo('projects.members.manage'));
        $this->assertDatabaseHas('model_has_roles', [
            'role_id' => $projectRole->id,
            'project_id' => $project->id,
            'model_type' => $manager->getMorphClass(),
            'model_id' => $manager->id,
        ]);
        $this->actingAs($manager)
            ->get("/projects/{$project->code}")
            ->assertOk();

        $this->actingAs($viewer)
            ->patch("/projects/{$project->code}", ['name' => 'Nope', ...$this->validPayload()])
            ->assertForbidden();

        $this->actingAs($manager)
            ->patch("/projects/{$project->code}", [
                ...$this->validPayload(),
                'name' => 'Project Alpha',
                'status' => 'paused',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'name' => 'Project Alpha',
            'status' => 'paused',
        ]);

        $this->actingAs($viewer)
            ->delete("/projects/{$project->code}")
            ->assertForbidden();

        $this->actingAs($manager)
            ->delete("/projects/{$project->code}")
            ->assertRedirect();

        $this->assertSoftDeleted('projects', ['id' => $project->id]);
    }

    public function test_project_validation_rejects_duplicate_code_and_invalid_date_range(): void
    {
        $this->seed(PermissionSeeder::class);
        $manager = $this->userWithPermissions(['projects.create']);
        \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $manager->id,
            'name' => 'Existing Project',
            'code' => 'PROJECT-A',
        ]);

        $this->actingAs($manager)
            ->post('/projects', $this->validPayload())
            ->assertSessionHasErrors('code');

        $this->actingAs($manager)
            ->post('/projects', [
                ...$this->validPayload(),
                'code' => 'PROJECT-B',
                'starts_at' => '2026-03-01',
                'ends_at' => '2026-02-01',
            ])
            ->assertSessionHasErrors('ends_at');
    }

    public function test_project_update_keeps_its_scope_identity_in_sync(): void
    {
        $this->seed(PermissionSeeder::class);
        $manager = $this->userWithPermissions(['projects.create', 'projects.update', 'projects.view']);
        $this->actingAs($manager)->post('/projects', $this->validPayload())->assertSessionHasNoErrors();
        $project = Project::where('code', 'PROJECT-A')->firstOrFail();

        $this->patch("/projects/{$project->code}", $this->validPayload([
            'name' => 'Renamed project', 'code' => 'RENAMED-PROJECT', 'status' => 'paused',
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('finance_scopes', [
            'id' => $project->finance_scope_id, 'name' => 'Renamed project',
            'code' => 'RENAMED-PROJECT', 'status' => 'paused',
        ]);
        $this->assertSame($project->id, $project->fresh()->id);
        $this->assertSame($project->finance_scope_id, $project->fresh()->finance_scope_id);
        $this->get('/projects/PROJECT-A')->assertNotFound();
        // Members retain read access when a project is paused.
        $this->get('/projects/RENAMED-PROJECT')->assertOk();
    }

    public function test_project_with_dependent_records_cannot_be_deleted(): void
    {
        $this->seed(PermissionSeeder::class);
        $manager = $this->userWithPermissions(['projects.delete']);
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $manager->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ])->refresh();
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $manager->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'project-delete', 'guard_name' => 'web']);
        $role->givePermissionTo('projects.delete');
        app(PermissionProvider::class)->assignRole($manager, $project->financeScope, $role->id);
        Account::create([
            'created_by_user_id' => $manager->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
            'opening_balance' => 0,
        ]);

        $this->actingAs($manager)
            ->delete("/projects/{$project->code}")
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertNotSoftDeleted('projects', ['id' => $project->id]);
    }

    private function memberWithProject(): array
    {
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ]);
        $user = User::factory()->create();
        $role = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-member',
            'guard_name' => 'web',
        ]);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);

        return [$project, $user];
    }

    private function userWithPermissions(array $permissions): User
    {
        $role = Role::create([
            'name' => 'test-role-'.str()->random(8),
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);
        $user = User::factory()->create();
        $user->assignRole($role);

        if (in_array('projects.create', $permissions, true)) {
            $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
            FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
            $organizationRole = Role::create(['finance_scope_id' => $organization->id,
                'name' => 'organization-creator-'.str()->random(8), 'guard_name' => 'web']);
            $organizationRole->givePermissionTo('projects.create');
            app(PermissionProvider::class)->assignRole($user, $organization, $organizationRole->id);
        }

        return $user;
    }

    private function validPayload(array $overrides = []): array
    {
        return [
            'organization_id' => app(DefaultOrganizationScopeService::class)->getOrCreate()->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
            'description' => 'Internal project',
            'status' => 'active',
            'color' => '#2563eb',
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'is_active' => true,
            ...$overrides,
        ];
    }
}
