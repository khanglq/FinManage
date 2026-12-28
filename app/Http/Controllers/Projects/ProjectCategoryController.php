<?php

namespace App\Http\Controllers\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\StoreProjectCategoryRequest;
use App\Http\Requests\Projects\StoreProjectSubCategoryRequest;
use App\Http\Requests\Projects\UpdateProjectCategoryRequest;
use App\Http\Requests\Projects\UpdateProjectSubCategoryRequest;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Categories\CategoryTreeService;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Projects\ProjectMemberAccessGuard;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProjectCategoryController extends Controller
{
    public function __construct(private readonly CategoryTreeService $categoryTree) {}

    public function index(Request $request, Project $project): Response
    {
        $selection = app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::project($project));
        $allowedIds = $selection->allowedSubCategoryIds();
        $ancestors = SubCategory::query()->forProject($project)->whereIn('id', $allowedIds)
            ->pluck('path')->flatMap(fn ($path) => array_map('intval', array_filter(explode('/', (string) $path), 'ctype_digit')))->all();
        $visibleIds = array_values(array_unique([...$allowedIds, ...$ancestors]));

        return Inertia::render('Projects/Categories', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'status' => $project->status,
            ],
            'categories' => Category::query()
                ->forProject($project)
                ->where(fn ($query) => $query->whereIn('id', $selection->categoryIds())
                    ->orWhereHas('subCategories', fn ($sub) => $sub->whereIn('id', $visibleIds)))
                ->with(['subCategories' => fn ($query) => $query
                    ->forProject($project)
                    ->whereIn('id', $visibleIds)
                    ->orderBy('sort_order')
                    ->orderBy('name')])
                ->orderBy('type')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(StoreProjectCategoryRequest $request, Project $project): RedirectResponse
    {
        DB::transaction(function () use ($request, $project): void {
            [$project] = $this->lockAccess($request, $project, 'categories.create');
            $roleIds = app(PermissionProvider::class)->roleIdsForUserInScope($request->user(), $project->financeScope);
            $roleIds = Role::query()->where('finance_scope_id', $project->finance_scope_id)->whereIn('id', $roleIds)
                ->whereHas('permissions', fn ($query) => $query->where('name', 'categories.create'))->pluck('id');
            if ($roleIds->isEmpty()) {
                throw ValidationException::withMessages(['category' => __('lang.project_category_grant_role_required')]);
            }
            $category = Category::create([...$request->validated(), 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id]);
            foreach ($roleIds as $roleId) {
                RoleCategoryPermission::query()->firstOrCreate(['role_id' => $roleId, 'category_id' => $category->id]);
            }
        });

        return back()->with('success', __('lang.category_created'));
    }

    public function update(UpdateProjectCategoryRequest $request, Project $project, Category $category): RedirectResponse
    {
        DB::transaction(function () use ($request, $project, $category): void {
            [$project, $selection] = $this->lockAccess($request, $project, 'categories.update');
            $category = Category::query()->forProject($project)->lockForUpdate()->findOrFail($category->id);
            abort_unless(in_array((int) $category->id, $selection->categoryIds(), true), 404);
            $category->update($request->validated());
        });

        return back()->with('success', __('lang.category_updated'));
    }

    public function destroy(Request $request, Project $project, Category $category): RedirectResponse
    {
        DB::transaction(function () use ($request, $project, $category): void {
            [$project, $selection] = $this->lockAccess($request, $project, 'categories.delete');
            $category = Category::query()->forProject($project)->lockForUpdate()->findOrFail($category->id);
            abort_unless(in_array((int) $category->id, $selection->categoryIds(), true), 404);
            if ($category->subCategories()->exists()) {
                throw ValidationException::withMessages(['category' => __('lang.category_delete_blocked')]);
            }
            $category->delete();
        });

        return back()->with('success', __('lang.category_deleted'));
    }

    public function storeSubCategory(StoreProjectSubCategoryRequest $request, Project $project): RedirectResponse
    {
        DB::transaction(function () use ($request, $project): void {
            [$project, $selection] = $this->lockAccess($request, $project, 'categories.create');
            $data = $request->validated();
            $allowed = in_array((int) $data['category_id'], $selection->categoryIds(), true)
                || (! empty($data['parent_id']) && in_array((int) $data['parent_id'], $selection->allowedSubCategoryIds(), true));
            abort_unless($allowed, 404);
            $tree = $this->categoryTree->resolveDepthAndPath((int) $data['category_id'], $data['parent_id'] ?? null, project: $project);
            $subCategory = SubCategory::create([...$data, ...$tree, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id]);
            $this->categoryTree->finalizePath($subCategory);
        });

        return back()->with('success', __('lang.sub_category_created'));
    }

    public function updateSubCategory(
        UpdateProjectSubCategoryRequest $request,
        Project $project,
        SubCategory $subCategory,
    ): RedirectResponse {
        DB::transaction(function () use ($request, $project, $subCategory): void {
            [$project, $selection] = $this->lockAccess($request, $project, 'categories.update');
            $subCategory = SubCategory::query()->forProject($project)->lockForUpdate()->findOrFail($subCategory->id);
            abort_unless(in_array((int) $subCategory->id, $selection->allowedSubCategoryIds(), true), 404);
            $data = $request->validated();
            $sameParent = (int) ($data['parent_id'] ?? 0) === (int) ($subCategory->parent_id ?? 0)
                && (int) $data['category_id'] === (int) $subCategory->category_id;
            $targetAllowed = $sameParent || in_array((int) $data['category_id'], $selection->categoryIds(), true)
                || (! empty($data['parent_id']) && in_array((int) $data['parent_id'], $selection->allowedSubCategoryIds(), true));
            abort_unless($targetAllowed, 404);
            $tree = $this->categoryTree->resolveDepthAndPath((int) $data['category_id'], $data['parent_id'] ?? null, $subCategory, $project);
            $subCategory->update([...$data, ...$tree, 'project_id' => $project->id]);
            $this->categoryTree->rebuildSubtreePaths($subCategory->refresh());
        });

        return back()->with('success', __('lang.sub_category_updated'));
    }

    public function destroySubCategory(Request $request, Project $project, SubCategory $subCategory): RedirectResponse
    {
        DB::transaction(function () use ($request, $project, $subCategory): void {
            [$project, $selection] = $this->lockAccess($request, $project, 'categories.delete');
            $subCategory = SubCategory::query()->forProject($project)->lockForUpdate()->findOrFail($subCategory->id);
            abort_unless(in_array((int) $subCategory->id, $selection->allowedSubCategoryIds(), true), 404);
            $subCategory->delete();
        });

        return back()->with('success', __('lang.sub_category_deleted'));
    }

    private function lockAccess(Request $request, Project $project, string $permission): array
    {
        $scopeId = (int) $project->finance_scope_id;
        $parentId = (int) FinanceScope::query()->whereKey($scopeId)->value('parent_scope_id');
        abort_unless($parentId > 0, 404);
        return app(ScopeWriteFence::class)->run([$parentId, $scopeId], function () use ($request, $project, $scopeId, $parentId, $permission): array {
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);
            abort_unless((int) $project->finance_scope_id === $scopeId, 409);
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($scopeId);
            abort_unless((int) $scope->parent_scope_id === $parentId, 409);
            app(ProjectMemberAccessGuard::class)->assertActiveScope($scope);
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($request->user(), (int) $scope->id, 'category');
            $member = $scope->members()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
            $active = User::query()->whereKey($request->user()->id)->where('status', 'active')->exists();
            abort_unless($member && $active && app(ScopedPermissionReadLock::class)->allows($request->user(), $scope, $permission), 403);

            return [$project, app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::project($project))];
        });
    }
}
