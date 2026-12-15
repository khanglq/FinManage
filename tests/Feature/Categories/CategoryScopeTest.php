<?php

namespace Tests\Feature\Categories;

use App\Models\Category;
use App\Models\SubCategory;
use App\Services\Auth\CategoryScopeNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaction_category_filter_requires_an_explicit_finance_context(): void
    {
        $user = \App\Models\User::factory()->create();
        $before = \App\Models\FinanceScope::query()->count();
        try {
            app(\App\Services\Auth\CategoryScopeService::class)->applyToTransactions(\App\Models\Transaction::query(), $user);
            $this->fail('Transaction category filter must require a finance context.');
        } catch (\InvalidArgumentException) {
            $this->assertSame($before, \App\Models\FinanceScope::query()->count());
        }
    }

    public function test_category_grants_require_an_explicit_finance_context(): void
    {
        $user = \App\Models\User::factory()->create();
        $before = \App\Models\FinanceScope::query()->count();
        try {
            app(\App\Services\Auth\CategoryScopeService::class)->forUser($user);
            $this->fail('Category grants must require a finance context.');
        } catch (\InvalidArgumentException) {
            $this->assertSame($before, \App\Models\FinanceScope::query()->count());
        }
    }

    public function test_selectable_categories_require_an_explicit_finance_context(): void
    {
        $user = \App\Models\User::factory()->create();
        $before = \App\Models\FinanceScope::query()->count();
        try {
            app(\App\Services\Auth\CategoryScopeService::class)->allowedSubCategories($user);
            $this->fail('Selectable categories must require a finance context.');
        } catch (\InvalidArgumentException) {
            $this->assertSame($before, \App\Models\FinanceScope::query()->count());
        }
    }

    public function test_normalization_requires_an_explicit_scope(): void
    {
        $before = \App\Models\FinanceScope::query()->count();
        try {
            app(CategoryScopeNormalizer::class)->normalize([]);
            $this->fail('Category grant normalization must require a finance context.');
        } catch (\InvalidArgumentException) {
            $this->assertSame($before, \App\Models\FinanceScope::query()->count());
        }
    }

    public function test_selecting_parent_selects_all_descendants(): void
    {
        [$category, $level1, $level2, $level3] = $this->tree();

        $selection = app(CategoryScopeNormalizer::class)->normalize([
            ['type' => 'category', 'id' => $category->id],
        ], \App\Finance\FinanceContext::organization($category->finance_scope_id));

        $this->assertSame([$category->id], $selection->categoryIds());
        $this->assertSame([], $selection->subCategoryIds());
        $this->assertEqualsCanonicalizing([$level1->id, $level2->id, $level3->id], $selection->allowedSubCategoryIds());
    }

    public function test_unchecking_child_removes_parent_from_effective_scope(): void
    {
        [$category, $level1, $level2, $level3] = $this->tree();
        $sibling = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'parent_id' => $level1->id,
            'name' => 'Dinner',
            'depth' => 2,
            'path' => "/{$level1->id}/5/",
        ]);

        $selection = app(CategoryScopeNormalizer::class)->normalize([
            ['type' => 'category', 'id' => $category->id],
            ['type' => 'sub_category', 'id' => $level2->id],
        ], \App\Finance\FinanceContext::organization($category->finance_scope_id));

        $this->assertSame([], $selection->categoryIds());
        $this->assertSame([$level2->id], $selection->subCategoryIds());
        $this->assertContains($level3->id, $selection->allowedSubCategoryIds());
        $this->assertNotContains($sibling->id, $selection->allowedSubCategoryIds());
    }

    public function test_selecting_leaf_does_not_show_unselected_parent(): void
    {
        [, $level1, $level2, $level3] = $this->tree();

        $selection = app(CategoryScopeNormalizer::class)->normalize([
            ['type' => 'sub_category', 'id' => $level3->id],
        ], \App\Finance\FinanceContext::organization($level3->finance_scope_id));

        $this->assertSame([], $selection->categoryIds());
        $this->assertSame([$level3->id], $selection->subCategoryIds());
        $this->assertEqualsCanonicalizing([$level3->id], $selection->allowedSubCategoryIds());
        $this->assertNotContains($level1->id, $selection->allowedSubCategoryIds());
        $this->assertNotContains($level2->id, $selection->allowedSubCategoryIds());
    }

    private function tree(): array
    {
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $level1 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Meals', 'depth' => 1, 'path' => '/1/']);
        $level2 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'parent_id' => $level1->id, 'name' => 'Lunch', 'depth' => 2, 'path' => '/1/2/']);
        $level3 = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'parent_id' => $level2->id, 'name' => 'Office Lunch', 'depth' => 3, 'path' => '/1/2/3/']);

        return [$category, $level1, $level2, $level3];
    }
}
