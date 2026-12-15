<?php

namespace Tests\Feature\Projects;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PermissionTeamContext;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

use function getPermissionsTeamId;
use function setPermissionsTeamId;

class ProjectPermissionContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_context_uses_authorization_context_zero_and_restores_previous_context(): void
    {
        setPermissionsTeamId(99);

        $result = app(PermissionTeamContext::class)->runGlobal(function (): string {
            $this->assertSame(0, getPermissionsTeamId());

            return 'global-ok';
        });

        $this->assertSame('global-ok', $result);
        $this->assertSame(99, getPermissionsTeamId());
    }

    public function test_project_context_uses_project_finance_scope_id_and_resets_to_global(): void
    {
        FinanceScope::create([
            'type' => FinanceScopeType::Organization,
            'name' => 'Default Organization',
            'status' => 'active',
        ]);

        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => User::factory()->create()->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ])->refresh();

        $this->assertNotSame($project->id, $project->finance_scope_id);

        app(PermissionTeamContext::class)->runForProject($project, function () use ($project): void {
            $this->assertSame($project->finance_scope_id, getPermissionsTeamId());
        });

        $this->assertSame(0, getPermissionsTeamId());
    }

    public function test_project_context_resets_to_global_when_callback_throws(): void
    {
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => User::factory()->create()->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ]);

        try {
            app(PermissionTeamContext::class)->runForProject($project, function (): void {
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertSame(0, getPermissionsTeamId());
    }

    public function test_permission_seeder_adds_project_permissions_to_admin(): void
    {
        $this->seed(PermissionSeeder::class);

        $admin = Role::where('name', 'admin')->firstOrFail();

        foreach ($this->projectPermissionKeys() as $permission) {
            $this->assertTrue(Permission::where('name', $permission)->exists(), $permission);
            $this->assertTrue($admin->hasPermissionTo($permission), $permission);
        }
    }

    public function test_project_route_context_resets_between_sequential_requests(): void
    {
        $user = User::factory()->create();
        FinanceScope::create([
            'type' => FinanceScopeType::Organization,
            'name' => 'Default Organization',
            'status' => 'active',
        ]);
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

        Route::middleware(['web', 'project.context'])->get('/__test/projects/{project}/team-context', function (Project $project) {
            return response()->json([
                'project_id' => $project->id,
                'request_project_id' => request()->attributes->get('project')?->id,
                'finance_scope_id' => $project->finance_scope_id,
                'request_finance_scope_id' => request()->attributes->get('financeScope')?->id,
                'team_id' => getPermissionsTeamId(),
            ]);
        });
        Route::middleware('web')->get('/__test/global-team-context', fn () => response()->json([
            'team_id' => getPermissionsTeamId(),
        ]));

        $this->actingAs($user)
            ->getJson("/__test/projects/{$projectA->code}/team-context")
            ->assertOk()
            ->assertJson([
                'project_id' => $projectA->id,
                'request_project_id' => $projectA->id,
                'finance_scope_id' => $projectA->finance_scope_id,
                'request_finance_scope_id' => $projectA->finance_scope_id,
                'team_id' => $projectA->finance_scope_id,
            ]);
        $this->assertSame(0, getPermissionsTeamId());

        $this->actingAs($user)
            ->getJson("/__test/projects/{$projectB->code}/team-context")
            ->assertOk()
            ->assertJson([
                'project_id' => $projectB->id,
                'request_project_id' => $projectB->id,
                'finance_scope_id' => $projectB->finance_scope_id,
                'request_finance_scope_id' => $projectB->finance_scope_id,
                'team_id' => $projectB->finance_scope_id,
            ]);
        $this->assertSame(0, getPermissionsTeamId());

        $this->actingAs($user)
            ->getJson('/__test/global-team-context')
            ->assertOk()
            ->assertJson(['team_id' => 0]);
    }

    public function test_project_pages_share_global_and_active_project_context_separately(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $projectA = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ]);
        $projectB = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Project B',
            'code' => 'PROJECT-B',
        ]);
        $user = User::factory()->create();
        $globalRole = Role::create([
            'project_id' => null,
            'name' => 'global-settings-reader',
            'guard_name' => 'web',
        ]);
        $globalRole->givePermissionTo('settings.view');
        $projectRoleA = Role::create([
            'project_id' => $projectA->id, 'finance_scope_id' => $projectA->finance_scope_id,
            'name' => 'project-a-dashboard-reader',
            'guard_name' => 'web',
        ]);
        $projectRoleA->givePermissionTo(['dashboard.view', 'transactions.view']);
        $projectRoleB = Role::create([
            'project_id' => $projectB->id, 'finance_scope_id' => $projectB->finance_scope_id,
            'name' => 'project-b-dashboard-reader',
            'guard_name' => 'web',
        ]);
        $projectRoleB->givePermissionTo('dashboard.view');
        $user->roles()->attach($globalRole->id, ['project_id' => 0, 'finance_scope_id' => 0]);
        $user->roles()->attach($projectRoleA->id, [
            'project_id' => $projectA->id,
            'finance_scope_id' => $projectA->finance_scope_id,
        ]);
        $user->roles()->attach($projectRoleB->id, [
            'project_id' => $projectB->id,
            'finance_scope_id' => $projectB->finance_scope_id,
        ]);
        foreach ([$projectA, $projectB] as $project) {
            \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        }

        $this->actingAs($user)
            ->get("/projects/{$projectA->code}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.global_permissions', ['settings.view'])
                ->where('auth.project_permissions', ['dashboard.view', 'transactions.view'])
                ->where('auth.permissions', ['dashboard.view', 'transactions.view'])
                ->has('projects.accessible', 2)
                ->where('projects.accessible.0', [
                    'id' => $projectA->id,
                    'name' => 'Project A',
                    'code' => 'PROJECT-A',
                    'status' => 'active',
                    'color' => null,
                ])
                ->where('projects.active.id', $projectA->id)
                ->where('projects.active.name', 'Project A'));
    }

    /**
     * @return list<string>
     */
    private function projectPermissionKeys(): array
    {
        return [
            'projects.view',
            'projects.create',
            'projects.update',
            'projects.delete',
            'projects.members.manage',
            'projects.roles.manage',
        ];
    }
}
