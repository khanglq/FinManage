<?php

namespace Tests\Feature\Projects;

use App\Finance\FinanceContext;
use App\Models\Category;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProjectCategoryScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_category_scope_only_allows_common_categories(): void
    {
        $user = User::factory()->create();
        [, $commonSubCategory] = $this->categoryTree('Common Food');
        [, $projectSubCategory] = $this->categoryTree('Project Food', \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ]));
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'org-category-reader', 'guard_name' => 'web']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);

        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $commonSubCategory->id],
            ['type' => 'sub_category', 'id' => $projectSubCategory->id],
        ]);

        $selection = app(CategoryScopeService::class)->forUser($user, FinanceContext::organization($organization));

        $this->assertSame([$commonSubCategory->id], $selection->allowedSubCategoryIds());
    }

    public function test_project_category_scope_uses_only_current_project_categories(): void
    {
        $owner = User::factory()->create();
        $projectA = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $projectB = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $user = User::factory()->create();
        [, $globalOnlySubCategory] = $this->categoryTree('Global Only');
        [, $commonSubCategory] = $this->categoryTree('Common Project Scope');
        [, $projectASubCategory] = $this->categoryTree('Project A Category', $projectA);
        [, $projectBSubCategory] = $this->categoryTree('Project B Category', $projectB);
        $globalRole = $this->globalRole('global-category-reader');
        $projectRole = $this->projectRole($projectA, 'project-category-reader');
        $user->assignRole($globalRole);
        $user->roles()->attach($projectRole->id, [
            'project_id' => $projectA->id,
            'finance_scope_id' => $projectA->finance_scope_id,
        ]);

        // A stray grant on a system role must not leak into Project scope.
        \App\Models\RoleCategoryPermission::create(['role_id' => $globalRole->id, 'sub_category_id' => $globalOnlySubCategory->id]);
        app(RolePermissionService::class)->syncCategoryScope($projectRole, [
            ['type' => 'sub_category', 'id' => $commonSubCategory->id],
            ['type' => 'sub_category', 'id' => $projectASubCategory->id],
            ['type' => 'sub_category', 'id' => $projectBSubCategory->id],
        ]);

        $selection = app(CategoryScopeService::class)->forUser($user, FinanceContext::project($projectA));

        $this->assertEqualsCanonicalizing(
            [$projectASubCategory->id],
            $selection->allowedSubCategoryIds(),
        );
        $this->assertNotContains($globalOnlySubCategory->id, $selection->allowedSubCategoryIds());
        $this->assertNotContains($commonSubCategory->id, $selection->allowedSubCategoryIds());
        $this->assertNotContains($projectBSubCategory->id, $selection->allowedSubCategoryIds());
    }

    public function test_project_manager_permission_does_not_bypass_category_grants(): void
    {
        $this->seed(PermissionSeeder::class);

        $owner = User::factory()->create();
        $projectA = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $projectB = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $user = User::factory()->create();
        [, $commonSubCategory] = $this->categoryTree('Common Project Scope');
        [, $projectASubCategory] = $this->categoryTree('Project A Category', $projectA);
        [, $projectBSubCategory] = $this->categoryTree('Project B Category', $projectB);
        $projectRole = $this->projectRole($projectA, 'project-manager');
        $projectRole->givePermissionTo(['projects.roles.manage', 'transactions.view']);
        $user->roles()->attach($projectRole->id, [
            'project_id' => $projectA->id,
            'finance_scope_id' => $projectA->finance_scope_id,
        ]);

        $selection = app(CategoryScopeService::class)->forUser($user, FinanceContext::project($projectA));

        $this->assertNotContains($commonSubCategory->id, $selection->allowedSubCategoryIds());
        $this->assertNotContains($projectASubCategory->id, $selection->allowedSubCategoryIds());
        $this->assertNotContains($projectBSubCategory->id, $selection->allowedSubCategoryIds());
        RoleCategoryPermission::create(['role_id' => $projectRole->id, 'sub_category_id' => $projectASubCategory->id]);
        $selection = app(CategoryScopeService::class)->forUser($user->fresh(), FinanceContext::project($projectA));
        $this->assertContains($projectASubCategory->id, $selection->allowedSubCategoryIds());
    }

    public function test_persisted_foreign_project_scope_rows_are_ignored_for_current_project(): void
    {
        $owner = User::factory()->create();
        $projectA = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $projectB = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $user = User::factory()->create();
        [, $projectASubCategory] = $this->categoryTree('Project A Category', $projectA);
        [, $projectBSubCategory] = $this->categoryTree('Project B Category', $projectB);
        $projectRole = $this->projectRole($projectA, 'project-rogue-scope');
        $user->roles()->attach($projectRole->id, [
            'project_id' => $projectA->id,
            'finance_scope_id' => $projectA->finance_scope_id,
        ]);

        RoleCategoryPermission::create(['role_id' => $projectRole->id, 'sub_category_id' => $projectASubCategory->id]);
        RoleCategoryPermission::create(['role_id' => $projectRole->id, 'sub_category_id' => $projectBSubCategory->id]);

        $selection = app(CategoryScopeService::class)->forUser($user, FinanceContext::project($projectA));

        $this->assertSame([$projectASubCategory->id], $selection->allowedSubCategoryIds());
    }

    public function test_local_category_assertion_rejects_foreign_project_category(): void
    {
        $owner = User::factory()->create();
        $projectA = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $projectB = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $user = User::factory()->create();
        [, $commonSubCategory] = $this->categoryTree('Common Project Scope');
        [, $projectASubCategory] = $this->categoryTree('Project A Category', $projectA);
        [, $projectBSubCategory] = $this->categoryTree('Project B Category', $projectB);
        $projectRole = $this->projectRole($projectA, 'project-dimension-scope');
        $user->roles()->attach($projectRole->id, [
            'project_id' => $projectA->id,
            'finance_scope_id' => $projectA->finance_scope_id,
        ]);
        app(RolePermissionService::class)->syncCategoryScope($projectRole, [
            ['type' => 'sub_category', 'id' => $commonSubCategory->id],
            ['type' => 'sub_category', 'id' => $projectASubCategory->id],
        ]);

        app(CategoryScopeService::class)->assertAllowsProjectSubCategory(
            $user,
            FinanceContext::project($projectA),
            $projectASubCategory->id,
        );

        $this->expectException(ValidationException::class);

        app(CategoryScopeService::class)->assertAllowsProjectSubCategory(
            $user,
            FinanceContext::project($projectA),
            $projectBSubCategory->id,
        );
    }

    private function globalRole(string $name): Role
    {
        return Role::create([
            'name' => $name,
            'guard_name' => 'web',
            'display_name' => $name,
        ]);
    }

    private function projectRole(Project $project, string $name): Role
    {
        return Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => $name,
            'guard_name' => 'web',
            'display_name' => $name,
        ]);
    }

    /**
     * @return array{Category, SubCategory}
     */
    private function categoryTree(string $name, ?Project $project = null): array
    {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => $name,
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'name' => $name.' Sub',
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return [$category, $subCategory];
    }
}
