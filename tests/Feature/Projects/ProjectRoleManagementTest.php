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
