<?php

namespace App\Services\Auth;

use App\Finance\FinanceContext;
use App\Models\Category;
use App\Models\SubCategory;
use Illuminate\Database\Eloquent\Builder;

class CategoryScopeNormalizer
{
    public function normalize(array $rawNodes, ?FinanceContext $context = null): CategoryScopeSelection
    {
        if ($context === null) {
            throw new \InvalidArgumentException('Category grants require an explicit finance context.');
        }
        $rawCategoryIds = $this->idsByType($rawNodes, 'category');
        $rawSubCategoryIds = $this->idsByType($rawNodes, 'sub_category');

        $categoryIds = [];
        $subCategoryIds = [];
        $coveredSubCategoryIds = [];
        $allowedSubCategoryIds = [];

        foreach ($this->categoryContext(Category::query(), $context)->whereIn('id', $rawCategoryIds)->orderBy('id')->get() as $category) {
            $descendantIds = SubCategory::query()
                ->where('category_id', $category->id)
                ->where(function (Builder $query) use ($context): void {
                    $this->applySubCategoryContext($query, $context);
                })
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $selectedDescendantIds = array_values(array_intersect($descendantIds, $rawSubCategoryIds));

            if ($selectedDescendantIds !== [] && count($selectedDescendantIds) !== count($descendantIds)) {
                continue;
            }

            $categoryIds[] = (int) $category->id;
            $coveredSubCategoryIds = [...$coveredSubCategoryIds, ...$descendantIds];
            $allowedSubCategoryIds = [...$allowedSubCategoryIds, ...$descendantIds];
        }

        $subCategories = $this->applySubCategoryContext(SubCategory::query(), $context)
            ->whereIn('id', $rawSubCategoryIds)
            ->orderBy('depth')
            ->orderBy('id')
            ->get();

        foreach ($subCategories as $subCategory) {
            if (in_array((int) $subCategory->id, $coveredSubCategoryIds, true)) {
                continue;
            }

            $descendantIds = $this->descendantIds($subCategory);
            $selectedDescendantIds = array_values(array_intersect($descendantIds, $rawSubCategoryIds));

            if ($selectedDescendantIds !== [] && count($selectedDescendantIds) !== count($descendantIds)) {
                continue;
            }

            $branchIds = [(int) $subCategory->id, ...$descendantIds];
            $subCategoryIds[] = (int) $subCategory->id;
            $coveredSubCategoryIds = [...$coveredSubCategoryIds, ...$branchIds];
            $allowedSubCategoryIds = [...$allowedSubCategoryIds, ...$branchIds];
        }

        return new CategoryScopeSelection($categoryIds, $subCategoryIds, $allowedSubCategoryIds);
    }

    private function idsByType(array $nodes, string $type): array
    {
        return collect($nodes)
            ->filter(fn (array $node): bool => ($node['type'] ?? null) === $type && isset($node['id']))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function descendantIds(SubCategory $subCategory): array
    {
        return SubCategory::query()
            ->where('category_id', $subCategory->category_id)
            ->where('project_id', $subCategory->project_id)
            ->where('id', '!=', $subCategory->id)
            ->where('path', 'like', rtrim((string) $subCategory->path, '/').'/%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function categoryContext(Builder $query, FinanceContext $context): Builder
    {
        return $query->where('finance_scope_id', $context->financeScopeId());
    }

    private function applySubCategoryContext(Builder $query, FinanceContext $context): Builder
    {
        return $this->categoryContext($query, $context);
    }
}
