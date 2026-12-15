<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        $financeScopeId = app(DefaultOrganizationScopeService::class)->id();
        $categories = [
            ['name' => 'Salary', 'type' => 'income', 'color' => '#198754', 'icon' => 'wallet', 'sort_order' => 10],
            ['name' => 'Freelance', 'type' => 'income', 'color' => '#0d6efd', 'icon' => 'briefcase', 'sort_order' => 20],
            ['name' => 'Food', 'type' => 'expense', 'color' => '#dc3545', 'icon' => 'utensils', 'sort_order' => 10],
            ['name' => 'Transport', 'type' => 'expense', 'color' => '#fd7e14', 'icon' => 'car', 'sort_order' => 20],
            ['name' => 'Education', 'type' => 'expense', 'color' => '#6f42c1', 'icon' => 'book-open', 'sort_order' => 30],
            ['name' => 'Utilities', 'type' => 'expense', 'color' => '#20c997', 'icon' => 'plug', 'sort_order' => 40],
        ];

        foreach ($categories as $category) {
            Category::updateOrCreate(
                ['finance_scope_id' => $financeScopeId, 'name' => $category['name'], 'type' => $category['type']],
                $category + ['finance_scope_id' => $financeScopeId, 'is_active' => true],
            );
        }
    }
}
