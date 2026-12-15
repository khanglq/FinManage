<?php

namespace Tests\Feature\Categories;

use App\Models\Category;
use App\Models\SubCategory;
use App\Services\Categories\CategoryTreeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CategoryTreeTest extends TestCase
{
    use RefreshDatabase;

    public function test_subcategory_supports_three_level_tree(): void
    {
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $level1 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Meals', 'depth' => 1, 'path' => '/1/']);
        $level2 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'parent_id' => $level1->id, 'name' => 'Lunch', 'depth' => 2, 'path' => '/1/2/']);
        $level3 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'parent_id' => $level2->id, 'name' => 'Office Lunch', 'depth' => 3, 'path' => '/1/2/3/']);

        $this->assertTrue($level2->parent->is($level1));
        $this->assertTrue($level1->children->first()->is($level2));
        $this->assertTrue($level3->ancestors()->pluck('id')->contains($level1->id));
    }

    public function test_cannot_create_subcategory_below_depth_three(): void
    {
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $level1 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Meals', 'depth' => 1, 'path' => '/1/']);
        $level2 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'parent_id' => $level1->id, 'name' => 'Lunch', 'depth' => 2, 'path' => '/1/2/']);
        $level3 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'parent_id' => $level2->id, 'name' => 'Office Lunch', 'depth' => 3, 'path' => '/1/2/3/']);

        $this->expectException(ValidationException::class);

        app(CategoryTreeService::class)->assertValidParent($category->id, $level3->id);
    }

    public function test_cannot_move_subcategory_under_descendant(): void
    {
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $level1 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Meals', 'depth' => 1, 'path' => '/1/']);
        $level2 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'parent_id' => $level1->id, 'name' => 'Lunch', 'depth' => 2, 'path' => '/1/2/']);

        $this->expectException(ValidationException::class);

        app(CategoryTreeService::class)->assertValidParent($category->id, $level2->id, $level1);
    }

    public function test_parent_must_belong_to_same_root_category(): void
    {
        $food = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $transport = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Transport', 'type' => 'expense']);
        $fuel = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $transport->id, 'name' => 'Fuel', 'depth' => 1, 'path' => '/1/']);

        $this->expectException(ValidationException::class);

        app(CategoryTreeService::class)->assertValidParent($food->id, $fuel->id);
    }
}
