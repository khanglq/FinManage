<?php

namespace Tests\Feature\Projects;

use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Projects\ProjectAccessService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ProjectMembershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_only_sees_assigned_projects(): void
    {
        [$projectA, $projectB, $member] = $this->projectFixture();

        $projects = app(ProjectAccessService::class)->accessibleProjects($member);

        $this->assertSame([$projectA->id], $projects->pluck('id')->all());
        $this->assertFalse($projects->contains($projectB));
    }

    public function test_report_pages_and_exports_do_not_inherit_access_to_another_project(): void
    {
        [, $other, $member] = $this->projectFixture();
        $base = '/projects/'.$other->code.'/reports';
        foreach (['/hub', '/analysis/monthly', '/transactions/all', '/transactions/all/export', '/accounts', '/accounts/export', '/budgets', '/budgets/export'] as $path) {
            $this->actingAs($member)->get($base.$path)->assertNotFound();
        }
    }

    public function test_project_access_reads_finance_scope_assignment(): void
    {
        $owner = User::factory()->create();
        $projectA = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ])->refresh();
        $projectB = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Project B',
            'code' => 'PROJECT-B',
        ])->refresh();
        $member = User::factory()->create();
        $role = Role::create([
            'project_id' => $projectA->id,
            'finance_scope_id' => $projectA->finance_scope_id,
            'name' => 'project-a-member-by-scope',
            'guard_name' => 'web',
        ]);

        DB::table('model_has_roles')->insert([
            'role_id' => $role->id,
            'model_type' => User::class,
            'model_id' => $member->id,
            'project_id' => 0,
            'finance_scope_id' => $projectA->finance_scope_id,
        ]);
        DB::table('finance_scope_members')->insert(['finance_scope_id' => $projectA->finance_scope_id, 'user_id' => $member->id, 'status' => 'active']);

        $projects = app(ProjectAccessService::class)->accessibleProjects($member);

        $this->assertSame([$projectA->id], $projects->pluck('id')->all());
        $this->assertFalse($projects->contains($projectB));
        $this->assertTrue(app(ProjectAccessService::class)->canAccess($member, $projectA));
        $this->assertFalse(app(ProjectAccessService::class)->canAccess($member, $projectB));
    }

    public function test_member_can_open_projects_without_global_projects_view_permission(): void
    {
        [$projectA, $projectB, $member] = $this->projectFixture();

        $this->registerProjectsAccessTestRoute();

        $this->actingAs($member)
            ->getJson('/__test/projects-access')
            ->assertOk()
            ->assertJson([
                'projects' => [$projectA->name],
            ])
            ->assertDontSee($projectB->name);
    }

    public function test_project_member_middleware_reads_finance_scope_assignment(): void
    {
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ])->refresh();
        $member = User::factory()->create();
        $role = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-member-by-scope',
            'guard_name' => 'web',
        ]);

        DB::table('model_has_roles')->insert([
            'role_id' => $role->id,
            'model_type' => User::class,
            'model_id' => $member->id,
            'project_id' => 0,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        DB::table('finance_scope_members')->insert(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $member->id, 'status' => 'active']);

        Route::middleware(['web', 'project.context', 'project.member'])
            ->get('/__test/projects/{project}/member-only', fn (Project $project) => response()->json([
                'project' => $project->name,
            ]));

        $this->actingAs($member)
            ->getJson("/__test/projects/{$project->code}/member-only")
            ->assertOk()
            ->assertJson(['project' => 'Project A']);
    }

    public function test_removed_member_with_leftover_role_cannot_enter_project(): void
    {
        $this->seed(PermissionSeeder::class);
        [$project, , $member] = $this->projectFixture();
        Role::query()->where('finance_scope_id', $project->finance_scope_id)->firstOrFail()
            ->givePermissionTo(['accounts.view', 'accounts.create']);
        DB::table('finance_scope_members')->where('finance_scope_id', $project->finance_scope_id)->where('user_id', $member->id)->update([
            'status' => 'removed',
            'removed_at' => now(),
            'updated_at' => now(),
        ]);
        Route::middleware(['web', 'project.context', 'project.member'])
            ->get('/__test/projects/{project}/revoked-member', fn () => response()->json(['allowed' => true]));

        $this->actingAs($member)->getJson("/__test/projects/{$project->code}/revoked-member")->assertNotFound();
        $this->getJson("/projects/{$project->code}/accounts")->assertNotFound();
        $this->postJson("/projects/{$project->code}/accounts", ['name' => 'Denied', 'opening_balance' => 0])->assertNotFound();
        $this->assertFalse(app(ProjectAccessService::class)->canAccess($member, $project));
        $this->assertFalse(app(ProjectAccessService::class)->accessibleProjects($member)->contains($project));
        $this->assertNull(app(\App\Services\Scopes\WorkspaceEntryResolver::class)->project($member, $project));
    }

    public function test_outsider_cannot_open_projects_or_see_project_names(): void
    {
        [$projectA, $projectB] = $this->projectFixture();
        $outsider = User::factory()->create();

        $this->registerProjectsAccessTestRoute();

        $this->actingAs($outsider)
            ->getJson('/__test/projects-access')
            ->assertNotFound()
            ->assertDontSee($projectA->name)
            ->assertDontSee($projectB->name);
    }

    public function test_global_projects_view_permission_does_not_grant_project_membership(): void
    {
        [$projectA, $projectB] = $this->projectFixture();
        $this->seed(PermissionSeeder::class);
        $projectViewerRole = Role::create(['name' => 'project-viewer', 'guard_name' => 'web']);
        $projectViewerRole->givePermissionTo('projects.view');
        $dashboardRole = Role::create(['name' => 'dashboard-only', 'guard_name' => 'web']);
        $dashboardRole->givePermissionTo('dashboard.view');
        $projectViewer = User::factory()->create();
        $projectViewer->assignRole($projectViewerRole);
        $dashboardUser = User::factory()->create();
        $dashboardUser->assignRole($dashboardRole);

        $this->registerProjectsAccessTestRoute();

        $this->actingAs($projectViewer)
            ->getJson('/__test/projects-access')
            ->assertOk()
            ->assertJson([
                'projects' => [],
            ]);

        $this->actingAs($dashboardUser)
            ->getJson('/__test/projects-access')
            ->assertNotFound();
    }

    private function registerProjectsAccessTestRoute(): void
    {
        Route::middleware(['web', 'projects.access'])->get('/__test/projects-access', function (ProjectAccessService $accessService) {
            return response()->json([
                'projects' => $accessService->accessibleProjects(request()->user())
                    ->pluck('name')
                    ->values()
                    ->all(),
            ]);
        });
    }

    /**
     * @return array{0: Project, 1: Project, 2: User}
     */
    private function projectFixture(): array
    {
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
        $member = User::factory()->create();
        $role = Role::create([
            'project_id' => $projectA->id, 'finance_scope_id' => $projectA->finance_scope_id,
            'name' => 'project-member',
            'guard_name' => 'web',
        ]);

        $member->roles()->attach($role->id, [
            'project_id' => $projectA->id,
            'finance_scope_id' => $projectA->finance_scope_id,
        ]);
        DB::table('finance_scope_members')->insert(['finance_scope_id' => $projectA->finance_scope_id, 'user_id' => $member->id, 'status' => 'active']);

        return [$projectA, $projectB, $member];
    }
}
