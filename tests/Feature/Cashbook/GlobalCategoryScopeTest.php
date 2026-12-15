<?php

namespace Tests\Feature\Cashbook;

use App\Models\Category;
use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalCategoryScopeTest extends TestCase
{
    use RefreshDatabase;

    private function authorizeOrganizationCategoryManager(User $actor, ?Category $category = null): void
    {
        $scope = app(DefaultOrganizationScopeService::class)->getOrCreate();
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'category-scope-manager',
            'slug' => 'category-scope-manager', 'guard_name' => 'web', 'is_system' => false]);
        $role->givePermissionTo(['categories.view', 'categories.create', 'categories.update', 'categories.delete']);
        app(PermissionProvider::class)->assignRole($actor, $scope, $role->id);
        if ($category) {
            RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        }
    }

    public function test_legacy_category_routes_cannot_modify_personal_categories(): void
    {
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Private category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Private leaf']);
        $this->authorizeOrganizationCategoryManager($actor);
        $this->actingAs($actor)->put('/organizations/default-organization/categories/'.$category->id, ['name' => 'Changed', 'type' => 'expense'])->assertNotFound();
        $this->delete('/organizations/default-organization/categories/'.$category->id)->assertNotFound();
        $this->put('/organizations/default-organization/sub-categories/'.$leaf->id, ['category_id' => $category->id, 'name' => 'Changed'])->assertNotFound();
        $this->delete('/organizations/default-organization/sub-categories/'.$leaf->id)->assertNotFound();
        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name' => 'Private category', 'deleted_at' => null]);
        $this->assertDatabaseHas('sub_categories', ['id' => $leaf->id, 'name' => 'Private leaf', 'deleted_at' => null]);
    }

    public function test_legacy_subcategory_cannot_reference_a_personal_category_or_parent(): void
    {
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $private = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Private category', 'type' => 'expense']);
        $privateLeaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $private->id, 'name' => 'Private leaf']);
        $global = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Global category', 'type' => 'expense']);
        $this->authorizeOrganizationCategoryManager($actor, $global);
        $this->actingAs($actor)->post('/organizations/default-organization/sub-categories', ['category_id' => $private->id, 'name' => 'Wrong scope'])
            ->assertSessionHasErrors('category_id');
        $this->post('/organizations/default-organization/sub-categories', ['category_id' => $global->id, 'parent_id' => $privateLeaf->id, 'name' => 'Wrong parent'])
            ->assertSessionHasErrors('parent_id');
    }
}
