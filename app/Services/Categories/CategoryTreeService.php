<?php

namespace App\Services\Categories;

use App\Models\Category;
use App\Models\Project;
use App\Models\SubCategory;
use Illuminate\Validation\ValidationException;

class CategoryTreeService
{
    public function resolveDepthAndPath(int $categoryId, ?int $parentId, ?SubCategory $moving = null, ?Project $project = null): array
    {
        $this->assertValidParent($categoryId, $parentId, $moving, $project);

        if ($parentId === null) {
            return ['depth' => 1, 'path' => null];
        }

        $parent = SubCategory::query()->findOrFail($parentId);

        return [
            'depth' => $parent->depth + 1,
            'path' => null,
        ];
    }

    public function assertValidParent(int $categoryId, ?int $parentId, ?SubCategory $moving = null, ?Project $project = null): void
    {
        $this->assertCategoryInContext($categoryId, $project);

        if ($moving && (int) ($moving->project_id ?? 0) !== (int) ($project?->id ?? 0)) {
            $this->failParent();
        }

        if ($parentId === null) {
            return;
        }

        $parent = SubCategory::query()->find($parentId);

        if (
            ! $parent
            || (int) $parent->category_id !== $categoryId
            || (int) ($parent->project_id ?? 0) !== (int) ($project?->id ?? 0)
        ) {
            $this->failParent();
        }

        if ((int) $parent->depth >= 3) {
            $this->failParent();
        }

        if ($moving && ((int) $moving->id === (int) $parent->id || $parent->isDescendantOf($moving))) {
            $this->failParent();
        }
    }

    public function finalizePath(SubCategory $node): void
    {
        $path = $node->parent
            ? rtrim((string) $node->parent->path, '/').'/'.$node->id.'/'
            : '/'.$node->id.'/';

        $node->forceFill(['path' => $path])->save();
    }

    public function rebuildSubtreePaths(SubCategory $node): void
    {
        $this->finalizePath($node);

        $node->children()->get()->each(function (SubCategory $child): void {
            $child->forceFill([
                'project_id' => $child->parent->project_id,
                'category_id' => $child->parent->category_id,
                'depth' => $child->parent->depth + 1,
            ])->save();

            $this->rebuildSubtreePaths($child);
        });
    }

    private function failParent(): never
    {
        throw ValidationException::withMessages([
            'parent_id' => __('lang.invalid_sub_category_parent'),
        ]);
    }

    private function assertCategoryInContext(int $categoryId, ?Project $project): void
    {
        $exists = Category::query()
            ->whereKey($categoryId)
            ->where('project_id', $project?->id)
            ->exists();

        if (! $exists) {
            $this->failParent();
        }
    }
}
