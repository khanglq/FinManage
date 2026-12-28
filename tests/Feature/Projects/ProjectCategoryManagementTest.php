<?php

namespace Tests\Feature\Projects;

use App\Models\Category;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectCategoryManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_categories_wait_when_parent_scope_is_changing(): void
    {
        [$project, $user] = $this->projectMember(['categories.create']);
        $parentId = (int) $project->financeScope->parent_scope_id;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'project-category-parent-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);
        $this->actingAs($user)->postJson("/projects/{$project->code}/categories", $this->categoryPayload(['name' => 'Must wait']))
            ->assertStatus(409);
        $this->assertDatabaseMissing('categories', ['finance_scope_id' => $project->finance_scope_id, 'name' => 'Must wait']);
    }

    public function test_project_member_can_manage_category_tree_inside_active_project(): void
    {
        [$project, $user] = $this->projectMember(['categories.view', 'categories.create', 'categories.update', 'categories.delete']);

        $this->actingAs($user)
            ->post("/projects/{$project->code}/categories", $this->categoryPayload(['name' => 'Build Income', 'type' => 'income']))
            ->assertRedirect();

        $category = Category::where('name', 'Build Income')->firstOrFail();
        $this->assertSame($project->id, (int) $category->project_id);

        $this->actingAs($user)
            ->post("/projects/{$project->code}/sub-categories", $this->subCategoryPayload($category, ['name' => 'Milestone A']))
            ->assertRedirect();

        $subCategory = SubCategory::where('name', 'Milestone A')->firstOrFail();
        $this->assertSame($project->id, (int) $subCategory->project_id);
        $this->assertSame($category->id, (int) $subCategory->category_id);

        $this->actingAs($user)
            ->put("/projects/{$project->code}/categories/{$category->id}", $this->categoryPayload(['name' => 'Build Revenue', 'type' => 'income']))
            ->assertRedirect();
        $this->actingAs($user)
            ->put("/projects/{$project->code}/sub-categories/{$subCategory->id}", $this->subCategoryPayload($category, ['name' => 'Milestone Revenue']))
            ->assertRedirect();

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name' => 'Build Revenue', 'project_id' => $project->id]);
        $this->assertDatabaseHas('sub_categories', ['id' => $subCategory->id, 'name' => 'Milestone Revenue', 'project_id' => $project->id]);

        $this->actingAs($user)
            ->delete("/projects/{$project->code}/sub-categories/{$subCategory->id}")
            ->assertRedirect();
        $this->actingAs($user)
            ->delete("/projects/{$project->code}/categories/{$category->id}")
            ->assertRedirect();

        $this->assertSoftDeleted('sub_categories', ['id' => $subCategory->id]);
        $this->assertSoftDeleted('categories', ['id' => $category->id]);
    }

    public function test_project_category_page_excludes_common_and_other_project_categories(): void
    {
        [$project, $user] = $this->projectMember(['categories.view']);
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $user->id, 'name' => 'Other Project', 'code' => 'PROJECT-B']);
        Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Common Category', 'type' => 'expense']);
        Category::create(['project_id' => $otherProject->id, 'finance_scope_id' => $otherProject->finance_scope_id, 'name' => 'Other Project Category', 'type' => 'expense']);
        $visibleCategory = Category::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'Current Project Category', 'type' => 'expense']);
        $this->grantCategory($project, $visibleCategory);

        $this->actingAs($user)
            ->get("/projects/{$project->code}/categories")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Categories')
                ->where('project.id', $project->id)
                ->has('categories', 1)
                ->where('categories.0.name', 'Current Project Category'));
    }

    public function test_project_sub_category_rejects_common_or_other_project_category_and_parent(): void
    {
        [$project, $user] = $this->projectMember(['categories.create']);
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $user->id, 'name' => 'Other Project', 'code' => 'PROJECT-B']);
        $projectCategory = Category::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'Project Category', 'type' => 'expense']);
        $commonCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Common Category', 'type' => 'expense']);
        $otherCategory = Category::create(['project_id' => $otherProject->id, 'finance_scope_id' => $otherProject->finance_scope_id, 'name' => 'Other Category', 'type' => 'expense']);
        $otherParent = $this->subCategory($otherCategory, 'Other Parent', $otherProject);

        $this->actingAs($user)
            ->post("/projects/{$project->code}/sub-categories", $this->subCategoryPayload($commonCategory))
            ->assertSessionHasErrors('category_id');

        $this->actingAs($user)
            ->post("/projects/{$project->code}/sub-categories", $this->subCategoryPayload($otherCategory))
            ->assertSessionHasErrors('category_id');

        $this->actingAs($user)
            ->post("/projects/{$project->code}/sub-categories", $this->subCategoryPayload($projectCategory, [
                'parent_id' => $otherParent->id,
            ]))
            ->assertSessionHasErrors('parent_id');
    }

    public function test_project_sub_category_depth_limit_matches_global_tree_rules(): void
    {
        [$project, $user] = $this->projectMember(['categories.create']);
        $category = Category::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'Project Category', 'type' => 'expense']);
        $this->grantCategory($project, $category);
        $level1 = $this->subCategory($category, 'Level 1', $project);
        $level2 = $this->subCategory($category, 'Level 2', $project, $level1);
        $level3 = $this->subCategory($category, 'Level 3', $project, $level2);

        $this->actingAs($user)
            ->post("/projects/{$project->code}/sub-categories", $this->subCategoryPayload($category, [
                'parent_id' => $level3->id,
                'name' => 'Level 4',
            ]))
            ->assertSessionHasErrors('parent_id');
    }

    /**
     * @param  list<string>  $permissions
     * @return array{Project, User}
     */
    private function projectMember(array $permissions): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $user = User::factory()->create();
        $role = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-category-manager-'.implode('-', $permissions),
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);

        return [$project, $user];
    }

    private function grantCategory(Project $project, Category $category): void
    {
        $role = Role::query()->where('finance_scope_id', $project->finance_scope_id)->firstOrFail();
        \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function categoryPayload(array $overrides = []): array
    {
        return [
            'name' => 'Project Category',
            'type' => 'expense',
            'description' => null,
            'color' => '#2563eb',
            'icon' => null,
            'is_active' => true,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function subCategoryPayload(Category $category, array $overrides = []): array
    {
        return [
            'category_id' => $category->id,
            'parent_id' => null,
            'name' => 'Project Sub Category',
            'description' => null,
            'color' => '#2563eb',
            'icon' => null,
            'is_active' => true,
            ...$overrides,
        ];
    }

    private function subCategory(Category $category, string $name, Project $project, ?SubCategory $parent = null): SubCategory
    {
        $subCategory = SubCategory::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'category_id' => $category->id,
            'parent_id' => $parent?->id,
            'name' => $name,
            'depth' => $parent ? $parent->depth + 1 : 1,
            'path' => '/pending/',
        ]);
        $path = $parent ? rtrim((string) $parent->path, '/')."/{$subCategory->id}/" : "/{$subCategory->id}/";
        $subCategory->update(['path' => $path]);

        return $subCategory;
    }
}
