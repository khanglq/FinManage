<?php

namespace App\Services\Auth;

use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class CategoryScopeService
{
    public function __construct(
        private readonly PermissionProvider $permissions,
        private readonly bool $includeArchived = false,
    ) {}

    /** Historical amounts remain visible only through the user's current role grants. */
    public function includingArchived(): self
    {
        return new self($this->permissions, true);
    }

    private function subCategories(): Builder
    {
        return SubCategory::query()->withTrashed($this->includeArchived);
    }

    public function forUser(User $user, ?FinanceContext $context = null): CategoryScopeSelection
    {
        if ($context === null) {
            throw new \InvalidArgumentException('Category grants require an explicit finance context.');
        }
        $roleIds = $this->roleIdsForContext($user, $context);

        if ($roleIds->isEmpty()) {
            return new CategoryScopeSelection([], [], []);
        }

        $scopeRows = RoleCategoryPermission::query()
            ->whereIn('role_id', $roleIds)
            ->get(['category_id', 'sub_category_id']);
        $grantedCategories = $this->categoryContext(Category::query()->withTrashed($this->includeArchived), $context)
            ->whereIn('id', $scopeRows->pluck('category_id')->filter()->unique())
            ->get(['id', 'deleted_at']);
        $categoryIds = $grantedCategories->whereNull('deleted_at')->pluck('id')->all();
        $archivedCategoryIds = $grantedCategories->whereNotNull('deleted_at')->pluck('id')->all();
        $selectedSubCategoryIds = $scopeRows->pluck('sub_category_id')->filter()->map('intval')->unique()->values()->all();

        if ($categoryIds === [] && $archivedCategoryIds === [] && $selectedSubCategoryIds === []) {
            return new CategoryScopeSelection([], [], []);
        }

        $selectedSubCategories = $this->categoryContext($this->subCategories(), $context)
            ->whereIn('id', $selectedSubCategoryIds)
            ->get(['id', 'category_id', 'path', 'deleted_at']);
        $selectedSubCategoryIds = $selectedSubCategories
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        $allowedSubCategoryIds = $this->categoryContext($this->subCategories(), $context)
            ->where(function (Builder $query) use ($categoryIds, $archivedCategoryIds, $selectedSubCategories): void {
                if ($categoryIds !== []) {
                    $query->whereIn('category_id', $categoryIds);
                } else {
                    $query->whereRaw('1 = 0');
                }

                if ($archivedCategoryIds !== []) {
                    $query->orWhere(fn (Builder $archived) => $archived
                        ->whereIn('category_id', $archivedCategoryIds)->whereNotNull('deleted_at'));
                }

                foreach ($selectedSubCategories as $subCategory) {
                    $query->orWhere('id', $subCategory->id)
                        ->orWhere(function (Builder $descendants) use ($subCategory): void {
                            $descendants
                                ->where('category_id', $subCategory->category_id)
                                ->when($subCategory->trashed(), fn (Builder $query) => $query->whereNotNull('deleted_at'))
                                ->where('path', 'like', rtrim((string) $subCategory->path, '/').'/%');
                        });
                }
            })
            ->pluck('id')
            ->map('intval')
            ->unique()
            ->values()
            ->all();

        return new CategoryScopeSelection($categoryIds, $selectedSubCategoryIds, $allowedSubCategoryIds);
    }

    public function allowsSubCategory(User $user, int $subCategoryId, ?FinanceContext $context = null): bool
    {
        return in_array($subCategoryId, $this->forUser($user, $context)->allowedSubCategoryIds(), true);
    }

    public function assertAllowsSubCategory(User $user, int $subCategoryId, ?FinanceContext $context = null, string $field = 'sub_category_id'): void
    {
        if (! $this->allowsSubCategory($user, $subCategoryId, $context)) {
            throw ValidationException::withMessages([
                $field => __('lang.sub_category_out_of_scope'),
            ]);
        }
    }

    public function assertAllowsCommonSubCategory(User $user, FinanceContext $context, int $subCategoryId, string $field = 'sub_category_id'): void
    {
        if (! $this->isCommonSubCategory($subCategoryId, $context) || ! $this->allowsSubCategory($user, $subCategoryId, $context)) {
            throw ValidationException::withMessages([
                $field => __('lang.sub_category_out_of_scope'),
            ]);
        }
    }

    public function assertAllowsProjectSubCategory(User $user, FinanceContext $context, int $subCategoryId, string $field = 'sub_category_id'): void
    {
        if (! $this->isCurrentProjectSubCategory($subCategoryId, $context) || ! $this->allowsSubCategory($user, $subCategoryId, $context)) {
            throw ValidationException::withMessages([
                $field => __('lang.sub_category_out_of_scope'),
            ]);
        }
    }

    public function authorizeSubCategory(User $user, int $subCategoryId, ?FinanceContext $context = null): void
    {
        abort_unless($this->allowsSubCategory($user, $subCategoryId, $context), 404);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function allowedSubCategories(User $user, FinanceContext|string|null $context = null, ?string $categoryType = null): Collection
    {
        if (! $context instanceof FinanceContext) {
            throw new \InvalidArgumentException('Selectable categories require an explicit finance context.');
        }

        $subCategories = $this->categoryContext($this->subCategories(), $context)
            ->with('category:id,project_id,name,type,is_active,deleted_at')
            ->whereIn('id', $this->forUser($user, $context)->allowedSubCategoryIds())
            ->when($categoryType, fn (Builder $query) => $query->whereHas(
                'category',
                fn (Builder $category) => $category->where('type', $categoryType),
            ))
            ->orderBy('depth')
            ->orderBy('name')
            ->get(['id', 'project_id', 'category_id', 'parent_id', 'name', 'depth', 'path', 'is_active', 'deleted_at']);

        $ancestorNames = SubCategory::query()
            ->whereIn('id', $this->ancestorIds($subCategories))
            ->pluck('name', 'id');

        return $subCategories->map(fn (SubCategory $subCategory): array => [
            'id' => $subCategory->id,
            'project_id' => $subCategory->project_id,
            'category_id' => $subCategory->category_id,
            'parent_id' => $subCategory->parent_id,
            'name' => $subCategory->name,
            'depth' => $subCategory->depth,
            'path' => $subCategory->path,
            'display_name' => $this->displayName($subCategory, $ancestorNames),
            'assignable' => ! $subCategory->trashed() && $subCategory->is_active && $subCategory->category && $subCategory->category->is_active && ! $subCategory->category->trashed(),
            'category' => $subCategory->category ? [
                'id' => $subCategory->category->id,
                'project_id' => $subCategory->category->project_id,
                'name' => $subCategory->category->name,
                'type' => $subCategory->category->type,
            ] : null,
        ]);
    }

    public function authorizeTransaction(User $user, Transaction $transaction, ?FinanceContext $context = null): void
    {
        if ($context === null) {
            throw new \InvalidArgumentException('Transaction authorization requires an explicit finance context.');
        }

        if ($context->isGlobal() || $context->isTeam()) {
            abort_unless($transaction->project_id === null, 404);
            abort_unless((int) $transaction->finance_scope_id === $context->financeScopeId(), 404);

            $subCategoryId = $transaction->sub_category_id;
            abort_unless($subCategoryId, 404);

            try {
                $this->assertAllowsCommonSubCategory($user, $context, (int) $subCategoryId);
            } catch (ValidationException) {
                abort(404);
            }

            return;
        }

        if ($context->isProject()) {
            abort_unless((int) $transaction->finance_scope_id === $context->financeScopeId()
                && $transaction->sub_category_id, 404);
            try {
                $this->assertAllowsProjectSubCategory($user, $context, (int) $transaction->sub_category_id);
            } catch (ValidationException) {
                abort(404);
            }

            return;
        }

        abort_unless((int) $transaction->finance_scope_id === $context->financeScopeId()
            && $transaction->project_id === null && $transaction->sub_category_id, 404);
        $this->authorizeSubCategory($user, (int) $transaction->sub_category_id, $context);
    }

    public function applyToTransactions(Builder $query, User $user, ?FinanceContext $context = null): Builder
    {
        if ($context === null) {
            throw new \InvalidArgumentException('Transaction category filtering requires an explicit finance context.');
        }
        $allowedIds = $this->forUser($user, $context)->allowedSubCategoryIds();

        if ($allowedIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('finance_scope_id', $context->financeScopeId())
            ->whereIn('sub_category_id', $allowedIds);
    }

    private function roleIdsForContext(User $user, FinanceContext $context): Collection
    {
        $roleIds = $this->permissions->roleIdsForUserInScope(
            $user,
            FinanceScope::query()->findOrFail($context->financeScopeId()),
        );

        return collect($roleIds)
            ->map(fn ($roleId): int => (int) $roleId)
            ->unique()
            ->values();
    }

    private function categoryContext(Builder $query, FinanceContext $context): Builder
    {
        $scopeId = $context->financeScopeId();
        return $query->where('finance_scope_id', $scopeId);
    }

    private function projectOrganization(int $scopeId): Builder
    {
        return FinanceScope::query()->select('id')->where('type', 'organization')
            ->whereIn('id', FinanceScope::query()->select('parent_scope_id')->whereKey($scopeId));
    }

    private function isCommonSubCategory(int $subCategoryId, FinanceContext $context): bool
    {
        $query = $this->subCategories()->whereKey($subCategoryId);

        return $context->isProject()
            ? $query->whereIn('finance_scope_id', $this->projectOrganization($context->financeScopeId()))->exists()
            : $query->where('finance_scope_id', $context->financeScopeId())->exists();
    }

    private function isCurrentProjectSubCategory(int $subCategoryId, FinanceContext $context): bool
    {
        return $context->isProject()
            && $this->subCategories()
                ->whereKey($subCategoryId)
                ->where('finance_scope_id', $context->financeScopeId())
                ->exists();
    }

    private function ancestorIds(Collection $subCategories): array
    {
        return $subCategories
            ->flatMap(fn (SubCategory $subCategory): array => $this->pathIds($subCategory))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, string>  $ancestorNames
     */
    private function displayName(SubCategory $subCategory, Collection $ancestorNames): string
    {
        $parts = array_filter([$subCategory->category?->name]);

        foreach ($this->pathIds($subCategory) as $ancestorId) {
            if ($ancestorId !== (int) $subCategory->id && $ancestorNames->has($ancestorId)) {
                $parts[] = $ancestorNames->get($ancestorId);
            }
        }

        $parts[] = $subCategory->name;

        return implode(' / ', $parts);
    }

    private function pathIds(SubCategory $subCategory): array
    {
        return collect(explode('/', trim((string) $subCategory->path, '/')))
            ->filter()
            ->map(fn (string $id): int => (int) $id)
            ->values()
            ->all();
    }
}
