<?php

namespace Tests\Feature\Projects;

use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectRoleManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_role_matrix_lists_only_applicable_report_permissions(): void
    {
        $f = $this->roleFixture();
        $this->actingAs($f['manager'])->get('/projects/'.$f['project']->code.'/roles')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('permissionGroups', function ($groups): bool {
                $reports = collect($groups)->firstWhere('key', 'reports');
                return collect($reports['permissions'])->pluck('key')->all() === ['reports.categories.view', 'reports.export']
                    && $reports['permissions'][0]['label_key'] === 'permission_project_reports_view';
            }));
    }

    public function test_edit_preserves_existing_inapplicable_project_report_permission(): void
    {
        $f = $this->roleFixture();
        $f['managerRole']->givePermissionTo('reports.monthly.view');
        $role = Role::create(['project_id' => $f['project']->id, 'finance_scope_id' => $f['project']->finance_scope_id,
            'name' => 'legacy-report-reader', 'display_name' => 'Legacy report reader', 'guard_name' => 'web']);
        $role->givePermissionTo(['transactions.view', 'reports.monthly.view']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($f['manager']->fresh())->patch('/projects/'.$f['project']->code.'/roles/'.$role->id, $this->payload([
            'name' => 'legacy-report-reader', 'display_name' => 'Legacy report reader',
            'permissions' => ['transactions.view', 'reports.monthly.view'],
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($role->fresh()->hasPermissionTo('reports.monthly.view'));
    }

    public function test_project_role_changes_respect_scope_fence_and_revision(): void
    {
        $fixture = $this->roleFixture();
        $project = $fixture['project'];
        $scope = $project->financeScope;
        $before = (int) $scope->fresh()->data_revision;
        $this->actingAs($fixture['manager'])->post("/projects/{$project->code}/roles", $this->payload())
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertGreaterThan($before, (int) $scope->fresh()->data_revision);
        $role = Role::where('finance_scope_id', $scope->id)->where('name', 'project-finance-reader')->firstOrFail();
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'project-role-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $this->patchJson("/projects/{$project->code}/roles/{$role->id}", $this->payload(['display_name' => 'Blocked']))->assertStatus(409);
        $this->assertNotSame('Blocked', $role->fresh()->display_name);
    }

    public function test_project_roles_wait_when_parent_organization_is_changing(): void
    {
        $f = $this->roleFixture();
        $parentId = (int) $f['project']->financeScope->parent_scope_id;
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'project-role-parent-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);
        $this->actingAs($f['manager'])->postJson('/projects/'.$f['project']->code.'/roles', $this->payload())->assertStatus(409);
        $this->assertDatabaseMissing('roles', ['finance_scope_id' => $f['project']->finance_scope_id, 'name' => 'project-finance-reader']);
    }

    public function test_project_manager_can_manage_roles_only_with_local_category_scope(): void
    {
        $fixture = $this->roleFixture();

        $this->actingAs($fixture['manager'])
            ->get("/projects/{$fixture['project']->code}/roles")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Roles')
                ->where('project.id', $fixture['project']->id)
                ->has('roles', 1)
                ->has('categoryTree', 1)
                ->where('categoryTree.0.name', 'Project Category'));

        $this->actingAs($fixture['manager'])
            ->post("/projects/{$fixture['project']->code}/roles", $this->payload([
                'category_scope' => [
                    ['type' => 'sub_category', 'id' => $fixture['commonSub']->id],
                ],
            ]))->assertSessionHasErrors('category_scope');

        $this->actingAs($fixture['manager'])
            ->post("/projects/{$fixture['project']->code}/roles", $this->payload([
                'category_scope' => [
                    ['type' => 'sub_category', 'id' => $fixture['projectSub']->id],
                    ['type' => 'sub_category', 'id' => $fixture['otherProjectSub']->id],
                ],
            ]))
            ->assertSessionHasErrors('category_scope');

        $this->actingAs($fixture['manager'])
            ->post("/projects/{$fixture['project']->code}/roles", $this->payload([
                'category_scope' => [
                    ['type' => 'sub_category', 'id' => $fixture['projectSub']->id],
                ],
            ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $role = Role::where('name', 'project-finance-reader')->firstOrFail();
        $this->assertSame($fixture['project']->id, (int) $role->project_id);
        $this->assertTrue($role->hasPermissionTo('transactions.view'));
        $this->assertDatabaseMissing('role_category_permissions', [
            'role_id' => $role->id,
            'sub_category_id' => $fixture['commonSub']->id,
        ]);
        $this->assertDatabaseHas('role_category_permissions', [
            'role_id' => $role->id,
            'sub_category_id' => $fixture['projectSub']->id,
        ]);
        $this->assertDatabaseMissing('role_category_permissions', [
            'role_id' => $role->id,
            'sub_category_id' => $fixture['otherProjectSub']->id,
        ]);

        $this->actingAs($fixture['manager'])
            ->patch("/projects/{$fixture['project']->code}/roles/{$role->id}", $this->payload([
                'display_name' => 'Project Finance Editor',
                'permissions' => ['transactions.view', 'transactions.update'],
                'category_scope' => [
                    ['type' => 'sub_category', 'id' => $fixture['projectSub']->id],
                ],
            ]))
            ->assertRedirect();

        $role->refresh();
        $this->assertSame('Project Finance Editor', $role->display_name);
        $this->assertTrue($role->hasPermissionTo('transactions.update'));
        $this->assertDatabaseMissing('role_category_permissions', [
            'role_id' => $role->id,
            'sub_category_id' => $fixture['commonSub']->id,
        ]);

        $this->actingAs($fixture['manager'])
            ->delete("/projects/{$fixture['project']->code}/roles/{$role->id}")
            ->assertRedirect();

        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
    }

    public function test_manager_cannot_change_or_remove_own_role_even_with_a_backup(): void
    {
        $fixture = $this->roleFixture();
        $managerRole = $fixture['managerRole'];

        $this->actingAs($fixture['manager'])
            ->patch("/projects/{$fixture['project']->code}/roles/{$managerRole->id}", $this->payload([
                'name' => $managerRole->name,
                'display_name' => $managerRole->display_name,
                'permissions' => ['dashboard.view'],
            ]))
            ->assertSessionHasErrors('role');

        $this->actingAs($fixture['manager'])
            ->delete("/projects/{$fixture['project']->code}/roles/{$managerRole->id}")
            ->assertSessionHasErrors('role');

        $backupManager = User::factory()->create();
        $backupRole = Role::create([
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'project-backup-manager',
            'guard_name' => 'web',
            'display_name' => 'Project Backup Manager',
        ]);
        $backupRole->givePermissionTo('projects.roles.manage');
        $backupManager->roles()->attach($backupRole->id, [
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
        ]);

        $this->actingAs($fixture['manager'])
            ->delete("/projects/{$fixture['project']->code}/roles/{$managerRole->id}")
            ->assertSessionHasErrors('role');

        $this->assertDatabaseHas('roles', ['id' => $managerRole->id]);
    }

    public function test_project_manager_guard_reads_finance_scope_assignment(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ])->refresh();
        $managerRole = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-manager',
            'guard_name' => 'web',
        ]);
        $managerRole->givePermissionTo('projects.roles.manage');
        $backupRole = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-backup-manager',
            'guard_name' => 'web',
        ]);
        $backupRole->givePermissionTo('projects.roles.manage');
        $backupManager = User::factory()->create(['status' => 'active']);
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $backupManager->id, 'status' => 'active']);

        DB::table('model_has_roles')->insert([
            'role_id' => $backupRole->id,
            'model_type' => User::class,
            'model_id' => $backupManager->id,
            'project_id' => 0,
            'finance_scope_id' => $project->finance_scope_id,
        ]);

        $this->assertTrue(app(RolePermissionService::class)->anotherActiveProjectManagerExists(
            $project,
            excludingRole: $managerRole,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function roleFixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A'])->refresh();
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B'])->refresh();
        $manager = User::factory()->create();
        $managerRole = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-manager',
            'guard_name' => 'web',
            'display_name' => 'Project Manager',
        ]);
        $managerRole->givePermissionTo(['projects.view', 'projects.roles.manage', 'projects.members.manage', 'transactions.view', 'transactions.update']);
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $manager->id, 'status' => 'active']);
        $manager->roles()->attach($managerRole->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);

        [, $commonSub] = $this->categoryTree('Common Category', null, $project->financeScope->parent_scope_id);
        [, $projectSub] = $this->categoryTree('Project Category', $project);
        [, $otherProjectSub] = $this->categoryTree('Other Project Category', $otherProject);
        RoleCategoryPermission::create(['role_id' => $managerRole->id, 'sub_category_id' => $commonSub->id]);
        RoleCategoryPermission::create(['role_id' => $managerRole->id, 'sub_category_id' => $projectSub->id]);

        return [
            'project' => $project,
            'manager' => $manager,
            'managerRole' => $managerRole,
            'commonSub' => $commonSub,
            'projectSub' => $projectSub,
            'otherProjectSub' => $otherProjectSub,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'project-finance-reader',
            'display_name' => 'Project Finance Reader',
            'description' => null,
            'permissions' => ['transactions.view'],
            'category_scope' => [],
            ...$overrides,
        ];
    }

    /**
     * @return array{Category, SubCategory}
     */
    private function categoryTree(string $name, ?Project $project = null, ?int $scopeId = null): array
    {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? $scopeId,
            'name' => $name,
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? $scopeId,
            'category_id' => $category->id,
            'name' => "{$name} Sub",
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return [$category, $subCategory->refresh()];
    }
}
