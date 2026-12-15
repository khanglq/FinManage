<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Database\Seeder;

class CategoryScopeSeeder extends Seeder
{
    public function run(): void
    {
        $categoryIds = Category::where('finance_scope_id', app(DefaultOrganizationScopeService::class)->id())->pluck('id');

        Role::query()
            ->whereIn('name', ['admin', 'user'])
            ->get()
            ->each(function (Role $role) use ($categoryIds): void {
                if ($role->categoryPermissions()->exists()) {
                    return;
                }

                foreach ($categoryIds as $categoryId) {
                    RoleCategoryPermission::create([
                        'role_id' => $role->id,
                        'category_id' => $categoryId,
                        'sub_category_id' => null,
                    ]);
                }
            });
    }
}
