<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\SubCategory;
use App\Services\Categories\CategoryTreeService;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Database\Seeder;

class SubCategorySeeder extends Seeder
{
    public function run(): void
    {
        $financeScopeId = app(DefaultOrganizationScopeService::class)->id();
        $items = [
            'Salary' => ['Monthly Salary', 'Bonus'],
            'Freelance' => ['Client Project', 'Consulting'],
            'Food' => ['Lunch', 'Coffee', 'Groceries'],
            'Transport' => ['Fuel', 'Ride Hailing'],
            'Education' => ['Course', 'Books'],
            'Utilities' => ['Electricity', 'Internet'],
        ];

        foreach ($items as $categoryName => $subCategories) {
            $category = Category::where('finance_scope_id', $financeScopeId)->where('name', $categoryName)->firstOrFail();

            foreach ($subCategories as $index => $name) {
                $subcategory = SubCategory::updateOrCreate(
                    ['category_id' => $category->id, 'name' => $name],
                    [
                        'finance_scope_id' => $category->finance_scope_id,
                        'sort_order' => ($index + 1) * 10,
                        'is_active' => true,
                    ],
                );
                if ($subcategory->wasRecentlyCreated) {
                    app(CategoryTreeService::class)->finalizePath($subcategory);
                }
            }
        }
    }
}
