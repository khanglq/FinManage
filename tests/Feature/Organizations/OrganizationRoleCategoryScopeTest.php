<?php

namespace Tests\Feature\Organizations;

use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationRoleCategoryScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_role_cannot_receive_scope_specific_category_grants(): void
    {
        $role = Role::create(['name' => 'system-role-without-scope', 'guard_name' => 'web']);
        $scopeCount = \App\Models\FinanceScope::query()->count();

        try {
            app(RolePermissionService::class)->syncCategoryScope($role, []);
            $this->fail('A system role must not acquire an implicit Organization category scope.');
        } catch (\LogicException) {
            $this->assertSame($scopeCount, \App\Models\FinanceScope::query()->count());
            $this->assertDatabaseMissing('role_category_permissions', ['role_id' => $role->id]);
        }
    }

    public function test_named_organization_role_grants_only_its_own_categories(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $service = app(OrganizationScopeService::class);
        $one = $service->create($owner, ['name' => 'One', 'code' => 'role-scope-one']);
        $two = $service->create($owner, ['name' => 'Two', 'code' => 'role-scope-two']);
        $role = Role::create(['finance_scope_id' => $one->id, 'name' => 'auditor', 'guard_name' => 'web']);
        $local = Category::create(['finance_scope_id' => $one->id, 'name' => 'Local', 'type' => 'expense']);
        $other = Category::create(['finance_scope_id' => $two->id, 'name' => 'Other', 'type' => 'expense']);

        $selection = app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'category', 'id' => $local->id],
            ['type' => 'category', 'id' => $other->id],
        ]);

        $this->assertSame([$local->id], $selection->categoryIds());
        $this->assertDatabaseHas('role_category_permissions', ['role_id' => $role->id, 'category_id' => $local->id]);
        $this->assertDatabaseMissing('role_category_permissions', ['role_id' => $role->id, 'category_id' => $other->id]);
    }
}
