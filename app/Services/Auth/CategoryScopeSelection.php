<?php

namespace App\Services\Auth;

final class CategoryScopeSelection
{
    /**
     * @param  array<int, int>  $categoryIds
     * @param  array<int, int>  $subCategoryIds
     * @param  array<int, int>  $allowedSubCategoryIds
     */
    public function __construct(
        private readonly array $categoryIds,
        private readonly array $subCategoryIds,
        private readonly array $allowedSubCategoryIds,
    ) {}

    public function categoryIds(): array
    {
        return $this->sorted($this->categoryIds);
    }

    public function subCategoryIds(): array
    {
        return $this->sorted($this->subCategoryIds);
    }

    public function allowedSubCategoryIds(): array
    {
        return $this->sorted($this->allowedSubCategoryIds);
    }

    public function nodes(): array
    {
        return [
            ...array_map(fn (int $id): array => ['type' => 'category', 'id' => $id], $this->categoryIds()),
            ...array_map(fn (int $id): array => ['type' => 'sub_category', 'id' => $id], $this->subCategoryIds()),
        ];
    }

    private function sorted(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }
}
