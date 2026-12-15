<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Scopes\WorkspaceEntryResolver;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NamedOrganizationCategoryManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_manages_categories_only_in_the_selected_organization(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $otherOwner = User::factory()->create(['status' => 'active']);
        $service = app(OrganizationScopeService::class);
        $organization = $service->create($owner, ['name' => 'Organization A', 'code' => 'org-a']);
        $other = $service->create($otherOwner, ['name' => 'Organization B', 'code' => 'org-b']);
        $category = Category::create(['finance_scope_id' => $organization->id, 'name' => 'Visible A', 'type' => 'expense']);
        $otherCategory = Category::create(['finance_scope_id' => $other->id, 'name' => 'Private B', 'type' => 'expense']);
        $ownerRole = Role::query()->where('finance_scope_id', $organization->id)->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $ownerRole->id, 'category_id' => $category->id]);
        $base = '/organizations/'.$organization->code;

        $this->actingAs($owner)->get($base.'/categories')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Categories/Index')->has('categories', 1)->where('categories.0.name', 'Visible A')
            ->where('categoryBasePath', $base));
        $this->post($base.'/sub-categories', ['category_id' => $category->id, 'name' => 'A leaf'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sub_categories', ['finance_scope_id' => $organization->id, 'category_id' => $category->id, 'name' => 'A leaf']);
        $this->postJson($base.'/sub-categories', ['category_id' => $otherCategory->id, 'name' => 'Cross scope'])->assertUnprocessable();
        $this->putJson($base.'/categories/'.$otherCategory->id, ['name' => 'Cross scope', 'type' => 'expense'])->assertNotFound();
        $this->assertDatabaseMissing('sub_categories', ['name' => 'Cross scope']);
    }

    public function test_member_only_sees_granted_categories_and_cannot_write_without_permission(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'Organization', 'code' => 'restricted-org']);
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'reader', 'guard_name' => 'web']);
        $role->givePermissionTo('categories.view');
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $member->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($member, $organization, $role->id);
        $visible = Category::create(['finance_scope_id' => $organization->id, 'name' => 'Visible', 'type' => 'expense']);
        Category::create(['finance_scope_id' => $organization->id, 'name' => 'Hidden', 'type' => 'expense']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $visible->id]);
        $base = '/organizations/'.$organization->code;

        $this->assertSame($base.'/categories', app(WorkspaceEntryResolver::class)->organization($member, $organization));
        $this->actingAs($member)->get($base.'/categories')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('categories', 1)->where('categories.0.name', 'Visible'));
        $this->postJson($base.'/categories', ['name' => 'Unauthorized', 'type' => 'expense'])->assertForbidden();
        $this->putJson($base.'/categories/'.$visible->id, ['name' => 'Unauthorized', 'type' => 'expense'])->assertForbidden();
        $this->assertDatabaseMissing('categories', ['name' => 'Unauthorized']);
        $this->actingAs(User::factory()->create(['status' => 'active']))->get($base.'/categories')->assertNotFound();
    }
}
