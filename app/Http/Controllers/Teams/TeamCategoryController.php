<?php

namespace App\Http\Controllers\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Teams\Concerns\ResolvesTeamFinanceScope;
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

class TeamCategoryController extends Controller
{
    use ResolvesTeamFinanceScope;

    public function __construct(private readonly CategoryTreeService $categoryTree) {}

    public function index(Request $request, FinanceScope $team): Response
    {
        $team = $this->teamScope($request);
        $selection = app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::team($team));
        $allowedIds = $selection->allowedSubCategoryIds();
        $ancestorIds = SubCategory::query()->where('finance_scope_id', $team->id)->whereIn('id', $allowedIds)
            ->pluck('path')->flatMap(fn ($path) => array_map('intval', array_filter(explode('/', (string) $path), 'ctype_digit')))->all();
        $visibleIds = array_values(array_unique([...$allowedIds, ...$ancestorIds]));

        return Inertia::render('Teams/Categories', [
            'team' => ['id' => $team->id, 'name' => $team->name, 'code' => $team->code],
            'categories' => Category::query()
                ->forFinanceScope($team)
                ->where(fn ($query) => $query->whereIn('id', $selection->categoryIds())
                    ->orWhereHas('subCategories', fn ($sub) => $sub->whereIn('id', $visibleIds)))
                ->with(['subCategories' => fn ($query) => $query
                    ->forFinanceScope($team)
                    ->whereIn('id', $visibleIds)
                    ->orderBy('sort_order')
                    ->orderBy('name')])
                ->orderBy('type')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
            'can_manage' => $team->status === 'active' && $request->user()->can('categories.create'),
            'can_create' => $team->status === 'active' && $request->user()->can('categories.create'),
            'can_update' => $team->status === 'active' && $request->user()->can('categories.update'),
            'can_delete' => $team->status === 'active' && $request->user()->can('categories.delete'),
        ]);
    }

    public function store(Request $request, FinanceScope $team): RedirectResponse
    {
        $team = $this->teamScope($request);

        $data = $this->validatedCategory($request, $team->id);
        DB::transaction(function () use ($request, $team, $data): void {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            abort_unless($team->type === FinanceScopeType::Team && $team->status === 'active', 404);
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($request->user(), (int) $team->id, 'category');
            $member = $team->members()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
            $active = User::query()->whereKey($request->user()->id)->where('status', 'active')->exists();
            abort_unless($member && $active && app(ScopedPermissionReadLock::class)->allows($request->user(), $team, 'categories.create'), 403);
            $category = Category::query()->create([...$data, 'finance_scope_id' => $team->id, 'project_id' => null]);
            $permissions = app(PermissionProvider::class);
            $owner = User::query()->find($team->owner_user_id);
            $roleIds = array_unique([...$permissions->roleIdsForUserInScope($request->user(), $team),
                ...($owner ? $permissions->roleIdsForUserInScope($owner, $team) : [])]);
            $managerRoles = Role::query()->where('finance_scope_id', $team->id)->whereIn('id', $roleIds)
                ->whereHas('permissions', fn ($query) => $query->where('name', 'categories.create'))
                ->pluck('id');
            foreach ($managerRoles as $roleId) {
                RoleCategoryPermission::query()->firstOrCreate(['role_id' => $roleId, 'category_id' => $category->id]);
            }
        });

        return back()->with('success', __('lang.category_created'));
    }

    public function update(Request $request, FinanceScope $team, Category $category): RedirectResponse
    {
        $team = $this->teamScope($request);
        $category = $this->teamCategory($request, $category);
        DB::transaction(function () use ($request, $team, $category): void {
            [$team, $selection] = $this->lockCategoryAccess($request, $team, 'categories.update');
            $category = Category::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($category->id);
            abort_unless(in_array((int) $category->id, $selection->categoryIds(), true), 404);
            $category->update($this->validatedCategory($request, $team->id, $category));
        });

        return back()->with('success', __('lang.category_updated'));
    }

    public function destroy(Request $request, FinanceScope $team, Category $category): RedirectResponse
    {
        $category = $this->teamCategory($request, $category);

        DB::transaction(function () use ($request, $team, $category): void {
            [$team, $selection] = $this->lockCategoryAccess($request, $team, 'categories.delete');
            $category = Category::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($category->id);
            abort_unless(in_array((int) $category->id, $selection->categoryIds(), true), 404);
            if ($category->subCategories()->exists()) {
                throw ValidationException::withMessages(['category' => __('lang.category_delete_blocked')]);
            }
            $category->delete();
        });

        return back()->with('success', __('lang.category_deleted'));
    }

    public function storeSubCategory(Request $request, FinanceScope $team): RedirectResponse
    {
        $team = $this->teamScope($request);
        DB::transaction(function () use ($request, $team): void {
            [$team, $selection] = $this->lockCategoryAccess($request, $team, 'categories.create');
            $data = $this->validatedSubCategory($request, $team->id);
            $allowed = in_array((int) $data['category_id'], $selection->categoryIds(), true)
                || (! empty($data['parent_id']) && in_array((int) $data['parent_id'], $selection->allowedSubCategoryIds(), true));
            abort_unless($allowed, 404);
            $tree = $this->categoryTree->resolveDepthAndPath((int) $data['category_id'], $data['parent_id'] ?? null);
            $subCategory = SubCategory::query()->create([...$data, ...$tree, 'finance_scope_id' => $team->id, 'project_id' => null]);
            $this->categoryTree->finalizePath($subCategory);
        });

        return back()->with('success', __('lang.sub_category_created'));
    }

    public function updateSubCategory(
        Request $request,
        FinanceScope $team,
        SubCategory $subCategory,
    ): RedirectResponse {
        $team = $this->teamScope($request);
        $subCategory = $this->teamSubCategory($request, $subCategory);
        DB::transaction(function () use ($request, $team, $subCategory): void {
            [$team, $selection] = $this->lockCategoryAccess($request, $team, 'categories.update');
            $subCategory = SubCategory::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($subCategory->id);
            abort_unless(in_array((int) $subCategory->id, $selection->allowedSubCategoryIds(), true), 404);
            $data = $this->validatedSubCategory($request, $team->id, $subCategory);
            $sameParent = (int) ($data['parent_id'] ?? 0) === (int) ($subCategory->parent_id ?? 0)
                && (int) $data['category_id'] === (int) $subCategory->category_id;
            $targetAllowed = $sameParent || in_array((int) $data['category_id'], $selection->categoryIds(), true)
                || (! empty($data['parent_id']) && in_array((int) $data['parent_id'], $selection->allowedSubCategoryIds(), true));
            abort_unless($targetAllowed, 404);
            $tree = $this->categoryTree->resolveDepthAndPath((int) $data['category_id'], $data['parent_id'] ?? null, $subCategory);
            $subCategory->update([...$data, ...$tree]);
            $this->categoryTree->rebuildSubtreePaths($subCategory->refresh());
        });

        return back()->with('success', __('lang.sub_category_updated'));
    }

    public function destroySubCategory(
        Request $request,
        FinanceScope $team,
        SubCategory $subCategory,
    ): RedirectResponse {
        $subCategory = $this->teamSubCategory($request, $subCategory);
        DB::transaction(function () use ($request, $team, $subCategory): void {
            [$team, $selection] = $this->lockCategoryAccess($request, $team, 'categories.delete');
            $subCategory = SubCategory::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($subCategory->id);
            abort_unless(in_array((int) $subCategory->id, $selection->allowedSubCategoryIds(), true), 404);
            $subCategory->delete();
        });

        return back()->with('success', __('lang.sub_category_deleted'));
    }

    private function lockCategoryAccess(Request $request, FinanceScope $team, string $permission): array
    {
        $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
        abort_unless($team->type === FinanceScopeType::Team && $team->status === 'active', 404);
        app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($request->user(), (int) $team->id, 'category');
        $member = $team->members()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        $active = User::query()->whereKey($request->user()->id)->where('status', 'active')->exists();
        abort_unless($member && $active && app(ScopedPermissionReadLock::class)->allows($request->user(), $team, $permission), 403);

        return [$team, app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::team($team))];
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedCategory(Request $request, int $scopeId, ?Category $category = null): array
    {
        return $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('categories')
                    ->where('finance_scope_id', $scopeId)
                    ->where('type', $request->input('type'))
                    ->ignore($category?->id),
            ],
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
    private function validatedSubCategory(Request $request, int $scopeId, ?SubCategory $subCategory = null): array
    {
        return $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('finance_scope_id', $scopeId)],
            'parent_id' => ['nullable', 'integer', Rule::exists('sub_categories', 'id')->where('finance_scope_id', $scopeId)],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('sub_categories')
                    ->where('finance_scope_id', $scopeId)
                    ->where('category_id', $request->input('category_id'))
                    ->ignore($subCategory?->id),
            ],
            'description' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'max:32'],
            'icon' => ['nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
