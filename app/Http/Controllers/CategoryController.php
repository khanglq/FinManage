<?php

namespace App\Http\Controllers;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Categories\CategoryTreeService;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    public function __construct(private readonly CategoryTreeService $categoryTree) {}

    public function index(Request $request): Response
    {
        $scope = $request->attributes->get('financeScope');
        $selection = app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::organization($scope));
        $allowedIds = $selection->allowedSubCategoryIds();
        $ancestors = SubCategory::query()->forFinanceScope($scope)->whereIn('id', $allowedIds)
            ->pluck('path')->flatMap(fn ($path) => array_map('intval', array_filter(explode('/', (string) $path), 'ctype_digit')))->all();
        $visibleIds = array_values(array_unique([...$allowedIds, ...$ancestors]));

        return Inertia::render('Categories/Index', [
            'categories' => Category::query()
                ->forFinanceScope($scope)
                ->where(fn ($query) => $query->whereIn('id', $selection->categoryIds())
                    ->orWhereHas('subCategories', fn ($sub) => $sub->whereIn('id', $visibleIds)))
                ->with(['subCategories' => fn ($query) => $query->forFinanceScope($scope)->whereIn('id', $visibleIds)])
                ->orderBy('type')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
            'categoryBasePath' => '/organizations/'.rawurlencode($scope->code),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedCategory($request);
        DB::transaction(function () use ($request, $data): void {
            [$scope] = $this->lockAccess($request, 'categories.create');
            $category = Category::create([...$data, 'finance_scope_id' => $scope->id, 'project_id' => null]);
            $permissions = app(PermissionProvider::class);
            $owner = User::query()->find($scope->owner_user_id);
            $roleIds = array_unique([...$permissions->roleIdsForUserInScope($request->user(), $scope),
                ...($owner ? $permissions->roleIdsForUserInScope($owner, $scope) : [])]);
            $roles = Role::query()->where('finance_scope_id', $scope->id)->whereIn('id', $roleIds)
                ->whereHas('permissions', fn ($query) => $query->where('name', 'categories.create'))->pluck('id');
            if ($roles->isEmpty()) {
                throw ValidationException::withMessages(['category' => __('lang.organization_category_grant_role_required')]);
            }
            foreach ($roles as $roleId) {
                RoleCategoryPermission::query()->firstOrCreate(['role_id' => $roleId, 'category_id' => $category->id]);
            }
        });

        return back()->with('success', __('lang.category_created'));
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        DB::transaction(function () use ($request, $category): void {
            [$scope, $selection] = $this->lockAccess($request, 'categories.update');
            $category = Category::query()->forFinanceScope($scope)->lockForUpdate()->findOrFail($category->id);
            abort_unless(in_array((int) $category->id, $selection->categoryIds(), true), 404);
            $category->update($this->validatedCategory($request));
        });

        return back()->with('success', __('lang.category_updated'));
    }

    public function destroy(Request $request, Category $category): RedirectResponse
    {
        $blocked = DB::transaction(function () use ($request, $category): bool {
            [$scope, $selection] = $this->lockAccess($request, 'categories.delete');
            $category = Category::query()->forFinanceScope($scope)->lockForUpdate()->findOrFail($category->id);
            abort_unless(in_array((int) $category->id, $selection->categoryIds(), true), 404);
            if ($category->subCategories()->exists()) {
                return true;
            }
            $category->delete();

            return false;
        });
        if ($blocked) {
            return back()->with('error', __('lang.category_delete_blocked'));
        }

        return back()->with('success', __('lang.category_deleted'));
    }

    public function storeSubCategory(Request $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            [$scope, $selection] = $this->lockAccess($request, 'categories.create');
            $data = $this->validatedSubCategory($request);
            $allowed = in_array((int) $data['category_id'], $selection->categoryIds(), true)
                || (! empty($data['parent_id']) && in_array((int) $data['parent_id'], $selection->allowedSubCategoryIds(), true));
            abort_unless($allowed, 404);
            $tree = $this->categoryTree->resolveDepthAndPath((int) $data['category_id'], $data['parent_id'] ?? null);
            $subCategory = SubCategory::create([...$data, ...$tree, 'finance_scope_id' => $scope->id, 'project_id' => null]);
            $this->categoryTree->finalizePath($subCategory);
        });

        return back()->with('success', __('lang.sub_category_created'));
    }

    public function updateSubCategory(Request $request, SubCategory $subCategory): RedirectResponse
    {
        DB::transaction(function () use ($request, $subCategory): void {
            [$scope, $selection] = $this->lockAccess($request, 'categories.update');
            $subCategory = SubCategory::query()->forFinanceScope($scope)->lockForUpdate()->findOrFail($subCategory->id);
            abort_unless(in_array((int) $subCategory->id, $selection->allowedSubCategoryIds(), true), 404);
            $data = $this->validatedSubCategory($request);
            $sameParent = (int) ($data['parent_id'] ?? 0) === (int) ($subCategory->parent_id ?? 0)
                && (int) $data['category_id'] === (int) $subCategory->category_id;
            $allowed = $sameParent || in_array((int) $data['category_id'], $selection->categoryIds(), true)
                || (! empty($data['parent_id']) && in_array((int) $data['parent_id'], $selection->allowedSubCategoryIds(), true));
            abort_unless($allowed, 404);
            $tree = $this->categoryTree->resolveDepthAndPath((int) $data['category_id'], $data['parent_id'] ?? null, $subCategory);
            $subCategory->update([...$data, ...$tree]);
            $this->categoryTree->rebuildSubtreePaths($subCategory->refresh());
        });

        return back()->with('success', __('lang.sub_category_updated'));
    }

    public function destroySubCategory(Request $request, SubCategory $subCategory): RedirectResponse
    {
        DB::transaction(function () use ($request, $subCategory): void {
            [$scope, $selection] = $this->lockAccess($request, 'categories.delete');
            $subCategory = SubCategory::query()->forFinanceScope($scope)->lockForUpdate()->findOrFail($subCategory->id);
            abort_unless(in_array((int) $subCategory->id, $selection->allowedSubCategoryIds(), true), 404);
            $subCategory->delete();
        });

        return back()->with('success', __('lang.sub_category_deleted'));
    }

    private function lockAccess(Request $request, string $permission): array
    {
        $scope = FinanceScope::query()->lockForUpdate()->findOrFail($request->attributes->get('financeScope')->id);
        abort_unless($scope->type === FinanceScopeType::Organization && $scope->status === 'active', 404);
        app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($request->user(), (int) $scope->id, 'category');
        $member = $scope->members()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        $active = User::query()->whereKey($request->user()->id)->where('status', 'active')->exists();
        abort_unless($member && $active && app(ScopedPermissionReadLock::class)->allows($request->user(), $scope, $permission), 403);

        return [$scope, app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::organization($scope))];
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedCategory(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(['income', 'expense'])],
            'description' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'max:32'],
            'icon' => ['nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedSubCategory(Request $request): array
    {
        $scopeId = $request->attributes->get('financeScope')->id;

        return $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('finance_scope_id', $scopeId)->whereNull('deleted_at')],
            'parent_id' => ['nullable', 'integer', Rule::exists('sub_categories', 'id')->where('finance_scope_id', $scopeId)->whereNull('deleted_at')],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'max:32'],
            'icon' => ['nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
