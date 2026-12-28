<?php

namespace App\Http\Controllers\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\StoreProjectRoleRequest;
use App\Http\Requests\Projects\UpdateProjectRoleRequest;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\Role;
use App\Services\Scopes\ScopeWriteFence;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Auth\PermissionCatalog;
use App\Services\Auth\RolePermissionService;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Projects\ProjectMemberAccessGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProjectRoleController extends Controller
{
    public function __construct(
        private readonly PermissionCatalog $permissionCatalog,
        private readonly RolePermissionService $rolePermissionService,
    ) {}

    public function index(Request $request, Project $project): Response
    {
        $selection = app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::project($project));
        $actorRoles = array_map('intval', app(PermissionProvider::class)->roleIdsForUserInScope($request->user(), $project->financeScope));

        return Inertia::render('Projects/Roles', [
            'project' => $this->projectPayload($project),
            'roles' => Role::query()
                ->where('project_id', $project->id)
                ->with(['permissions', 'categoryPermissions'])
                ->orderBy('display_name')
                ->get()
                ->map(fn (Role $role): array => $this->rolePayload($role, $selection->categoryIds(), $selection->allowedSubCategoryIds(), $actorRoles))
                ->values(),
            'permissionGroups' => collect($this->permissionCatalog->groups())->map(function (array $group): array {
                if ($group['key'] !== 'reports') return $group;
                $group['permissions'] = collect($group['permissions'])
                    ->filter(fn (array $item): bool => in_array($item['key'], ['reports.categories.view', 'reports.export'], true))
                    ->map(function (array $item): array {
                        if ($item['key'] === 'reports.categories.view') {
                            $item['label_key'] = 'permission_project_reports_view';
                            $item['description_key'] = 'permission_project_reports_view_description';
                        }
                        return $item;
                    })->values()->all();
                return $group;
            })->all(),
            'categoryTree' => $this->categoryTree($project, $selection->categoryIds(), $selection->allowedSubCategoryIds()),
        ]);
    }

    public function store(StoreProjectRoleRequest $request, Project $project): RedirectResponse
    {
        DB::transaction(function () use ($request, $project): void {
            [$project, $selection] = $this->lockAccess($request, $project);
            $data = $request->validated();
            $this->assertWithinScope($data['category_scope'] ?? [], $selection->categoryIds(), $selection->allowedSubCategoryIds());
            $this->assertDelegablePermissions($request, $project, $data['permissions'] ?? []);
            $this->rolePermissionService->createForProject($project, $data);
        });

        return back()->with('success', __('lang.role_created'));
    }

    public function update(UpdateProjectRoleRequest $request, Project $project, Role $role): RedirectResponse
    {
        DB::transaction(function () use ($request, $project, $role): void {
            [$project, $selection] = $this->lockAccess($request, $project);
            $role = Role::query()->where('project_id', $project->id)->where('finance_scope_id', $project->finance_scope_id)->lockForUpdate()->findOrFail($role->id);
            $this->assertRoleVisible($request, $project, $role, $selection->categoryIds(), $selection->allowedSubCategoryIds());
            $data = $request->validated();
            $this->assertWithinScope($data['category_scope'] ?? [], $selection->categoryIds(), $selection->allowedSubCategoryIds());
            $this->assertDelegablePermissions($request, $project, $data['permissions'] ?? []);
            $this->rolePermissionService->update($role, $data);
        });

        return back()->with('success', __('lang.role_updated'));
    }

    public function destroy(Request $request, Project $project, Role $role): RedirectResponse
    {
        DB::transaction(function () use ($request, $project, $role): void {
            [$project, $selection] = $this->lockAccess($request, $project);
            $role = Role::query()->where('project_id', $project->id)->where('finance_scope_id', $project->finance_scope_id)->lockForUpdate()->findOrFail($role->id);
            $this->assertRoleVisible($request, $project, $role, $selection->categoryIds(), $selection->allowedSubCategoryIds());
            $this->rolePermissionService->delete($role);
        });

        return back()->with('success', __('lang.role_deleted'));
    }

    private function lockAccess(Request $request, Project $project): array
    {
        $scopeId = (int) $project->finance_scope_id;
        $parentId = (int) FinanceScope::query()->whereKey($scopeId)->value('parent_scope_id');
        abort_unless($parentId > 0, 404);
        return app(ScopeWriteFence::class)->run([$parentId, $scopeId], function () use ($request, $project, $scopeId, $parentId): array {
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);
            abort_unless((int) $project->finance_scope_id === $scopeId, 409);
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($scopeId);
            abort_unless((int) $scope->parent_scope_id === $parentId, 409);
            app(ProjectMemberAccessGuard::class)->assertActiveScope($scope);
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($request->user(), (int) $scope->id, 'category_scope');
            $member = $scope->members()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
            $active = User::query()->whereKey($request->user()->id)->where('status', 'active')->exists();
            abort_unless($member && $active && app(ScopedPermissionReadLock::class)->allows($request->user(), $scope, 'projects.roles.manage'), 403);

            return [$project, app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::project($project))];
        });
    }

    private function assertWithinScope(array $nodes, array $categoryIds, array $subCategoryIds): void
    {
        foreach ($nodes as $node) {
            $allowed = $node['type'] === 'category' ? $categoryIds : $subCategoryIds;
            if (! in_array((int) $node['id'], $allowed, true)) {
                throw ValidationException::withMessages(['category_scope' => __('lang.sub_category_out_of_scope')]);
            }
        }
    }

    private function assertRoleVisible(Request $request, Project $project, Role $role, array $categoryIds, array $subCategoryIds): void
    {
        $actorRoles = app(PermissionProvider::class)->roleIdsForUserInScope($request->user(), $project->financeScope);
        if (in_array((int) $role->id, $actorRoles, true)) {
            throw ValidationException::withMessages(['role' => __('lang.role_in_use_cannot_change')]);
        }
        $nodes = $role->categoryPermissions()->lockForUpdate()->get()->map(fn ($grant): array => [
            'type' => $grant->category_id ? 'category' : 'sub_category',
            'id' => (int) ($grant->category_id ?: $grant->sub_category_id),
        ])->all();
        $this->assertWithinScope($nodes, $categoryIds, $subCategoryIds);
    }

    private function assertDelegablePermissions(Request $request, Project $project, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if (! app(ScopedPermissionReadLock::class)->allows($request->user(), $project->financeScope, $permission)) {
                throw ValidationException::withMessages(['permissions' => __('lang.role_permission_outside_scope')]);
            }
        }
    }

    private function projectPayload(Project $project): array
    {
        return [
            'id' => $project->id,
            'name' => $project->name,
            'code' => $project->code,
            'status' => $project->status,
        ];
    }

    private function rolePayload(Role $role, array $categoryIds, array $subCategoryIds, array $actorRoles): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'display_name' => $role->display_name,
            'description' => $role->description,
            'is_system' => $role->is_system,
            'can_edit' => ! in_array((int) $role->id, $actorRoles, true)
                && ! $role->categoryPermissions->contains(fn ($grant): bool => $grant->category_id
                    ? ! in_array((int) $grant->category_id, $categoryIds, true)
                    : ! in_array((int) $grant->sub_category_id, $subCategoryIds, true)),
            'permissions' => $role->permissions->pluck('name')->values(),
            'category_scope' => $role->categoryPermissions->filter(fn ($scope): bool => $scope->category_id
                ? in_array((int) $scope->category_id, $categoryIds, true)
                : in_array((int) $scope->sub_category_id, $subCategoryIds, true))->map(fn ($scope): array => [
                    'type' => $scope->category_id ? 'category' : 'sub_category',
                    'id' => (int) ($scope->category_id ?: $scope->sub_category_id),
                ])->values(),
        ];
    }

    private function categoryTree(Project $project, array $categoryIds, array $subCategoryIds)
    {
        $scopeIds = [$project->finance_scope_id, $project->financeScope->parent_scope_id];
        $ancestors = SubCategory::query()->whereIn('finance_scope_id', $scopeIds)->whereIn('id', $subCategoryIds)
            ->pluck('path')->flatMap(fn ($path) => array_map('intval', array_filter(explode('/', (string) $path), 'ctype_digit')))->all();
        $visibleIds = array_values(array_unique([...$subCategoryIds, ...$ancestors]));
        $tree = Category::query()->whereIn('finance_scope_id', $scopeIds)
            ->where(fn ($query) => $query->whereIn('id', $categoryIds)
                ->orWhereHas('subCategories', fn ($sub) => $sub->whereIn('id', $visibleIds)))
            ->with(['subCategories' => fn ($query) => $query->whereIn('finance_scope_id', $scopeIds)->whereIn('id', $visibleIds)
                ->with(['children' => fn ($children) => $children->whereIn('id', $visibleIds)
                    ->with(['children' => fn ($grandchildren) => $grandchildren->whereIn('id', $visibleIds)])])])
            ->orderBy('type')
            ->orderBy('project_id')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        $mark = function ($node) use (&$mark, $subCategoryIds): void {
            $node->setAttribute('grantable', in_array((int) $node->id, $subCategoryIds, true));
            if ($node->relationLoaded('children')) {
                $node->children->each($mark);
            }
        };
        $tree->each(function ($category) use ($categoryIds, $mark): void {
            $category->setAttribute('grantable', in_array((int) $category->id, $categoryIds, true));
            $category->subCategories->each($mark);
        });

        return $tree;
    }
}
