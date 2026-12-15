<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DefaultOrganizationCategoryAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_restricted_manager_sees_and_edits_only_granted_categories(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $org = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $org->id, 'name' => 'limited-category', 'slug' => 'limited-category', 'guard_name' => 'web']);
        $role->givePermissionTo(['categories.view', 'categories.update', 'categories.create', 'categories.delete']);
        FinanceScopeMember::create(['finance_scope_id' => $org->id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $org, $role->id);
        $allowed = Category::create(['finance_scope_id' => $org->id, 'name' => 'Allowed', 'type' => 'expense', 'is_active' => true]);
        $hidden = Category::create(['finance_scope_id' => $org->id, 'name' => 'Hidden', 'type' => 'expense', 'is_active' => true]);
        $allowedLeaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $allowed->id, 'name' => 'Allowed leaf', 'is_active' => true]);
        $hiddenLeaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $hidden->id, 'name' => 'Hidden leaf', 'is_active' => true]);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $allowed->id]);

        $this->actingAs($user)->get('/organizations/default-organization/categories')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('categories', 1)->where('categories.0.name', 'Allowed')->where('categoryBasePath', '/organizations/default-organization'));
        $this->putJson('/organizations/default-organization/categories/'.$hidden->id, ['name' => 'Wrong change', 'type' => 'expense'])->assertNotFound();
        $this->deleteJson('/organizations/default-organization/categories/'.$hidden->id)->assertNotFound();
        $this->putJson('/organizations/default-organization/sub-categories/'.$hiddenLeaf->id, ['category_id' => $hidden->id, 'name' => 'Wrong leaf'])->assertNotFound();
        $this->deleteJson('/organizations/default-organization/sub-categories/'.$hiddenLeaf->id)->assertNotFound();
        $this->postJson('/organizations/default-organization/sub-categories', ['category_id' => $hidden->id, 'name' => 'Wrong new leaf'])->assertNotFound();
        $this->put('/organizations/default-organization/sub-categories/'.$allowedLeaf->id, ['category_id' => $allowed->id, 'name' => 'Updated allowed leaf'])
            ->assertSessionHasNoErrors();
        $this->post('/organizations/default-organization/categories', ['name' => 'New allowed', 'type' => 'expense', 'is_active' => true])->assertSessionHasNoErrors();
        $created = Category::query()->where('name', 'New allowed')->firstOrFail();
        $this->assertDatabaseHas('role_category_permissions', ['role_id' => $role->id, 'category_id' => $created->id]);
        $this->post('/organizations/default-organization/sub-categories', ['category_id' => $created->id, 'name' => 'New allowed leaf', 'is_active' => true])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sub_categories', ['category_id' => $created->id, 'name' => 'New allowed leaf']);
        $this->assertDatabaseHas('categories', ['id' => $hidden->id, 'name' => 'Hidden']);
        $this->assertDatabaseMissing('sub_categories', ['name' => 'Wrong new leaf']);
    }
}
