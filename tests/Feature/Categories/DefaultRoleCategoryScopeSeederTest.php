<?php

namespace Tests\Feature\Categories;

use App\Models\Category;
use App\Models\Role;
use Database\Seeders\CategoryScopeSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DefaultRoleCategoryScopeSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_roles_are_seeded_with_all_root_category_scopes(): void
    {
        $this->seed(PermissionSeeder::class);
        $categories = collect([
            Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Income', 'type' => 'income']),
            Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Expense', 'type' => 'expense']),
        ]);

        $this->seed(CategoryScopeSeeder::class);

        foreach (['admin', 'user'] as $roleName) {
            $role = Role::where('name', $roleName)->firstOrFail();

            foreach ($categories as $category) {
                $this->assertDatabaseHas('role_category_permissions', [
                    'role_id' => $role->id,
                    'category_id' => $category->id,
                    'sub_category_id' => null,
                ]);
            }
        }
    }
}
