<?php

namespace App\Http\Controllers\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\SubCategory;
use App\Services\Auth\CategoryScopeService;
use App\Services\Auth\PermissionCatalog;
use App\Services\Organizations\OrganizationRoleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationRoleController extends Controller
{
    public function index(Request $request, FinanceScope $organization): Response
    {
        $permissions = app(PermissionProvider::class);
        $actor = $request->user();
        abort_unless($organization->status === 'active' && $actor->status === 'active'
            && $organization->members()->where('user_id', $actor->id)->where('status', 'active')->exists(), 403);
        $selection = app(CategoryScopeService::class)->forUser($actor, FinanceContext::organization($organization));
        $categoryIds = $selection->categoryIds();
        $subIds = $selection->allowedSubCategoryIds();
        $actorRoles = array_map('intval', $permissions->roleIdsForUserInScope($actor, $organization));
        $groups = collect(app(PermissionCatalog::class)->groups())->map(function (array $group) use ($permissions, $actor, $organization): array {
            $group['permissions'] = array_values(array_filter($group['permissions'], fn ($permission) => $permissions->canInScope($actor, $organization, $permission['key'])));

            return $group;
        })->filter(fn ($group) => $group['permissions'] !== [])->values();
        $roles = Role::query()->where('finance_scope_id', $organization->id)->with(['permissions', 'categoryPermissions'])->orderBy('display_name')->get()
            ->map(function (Role $role) use ($actorRoles, $categoryIds, $subIds, $permissions, $actor, $organization): array {
                $outside = $role->permissions->contains(fn ($permission) => ! $permissions->canInScope($actor, $organization, $permission->name))
                    || $role->categoryPermissions->contains(fn ($grant) => ! in_array((int) ($grant->category_id ?: $grant->sub_category_id), $grant->category_id ? $categoryIds : $subIds, true));

                return ['id' => $role->id, 'name' => $role->name, 'display_name' => $role->display_name, 'description' => $role->description,
                    'permissions' => $role->permissions->filter(fn ($permission) => $permissions->canInScope($actor, $organization, $permission->name))->pluck('name')->values(),
                    'category_scope' => $role->categoryPermissions->filter(fn ($grant) => in_array((int) ($grant->category_id ?: $grant->sub_category_id), $grant->category_id ? $categoryIds : $subIds, true))
                        ->map(fn ($grant) => ['type' => $grant->category_id ? 'category' : 'sub_category', 'id' => (int) ($grant->category_id ?: $grant->sub_category_id)])->values(),
                    'can_edit' => ! $outside && ! $role->is_system && $role->name !== 'organization-owner' && ! in_array((int) $role->id, $actorRoles, true)];
            });
        $ancestors = SubCategory::query()->where('finance_scope_id', $organization->id)->whereIn('id', $subIds)->pluck('path')
            ->flatMap(fn ($path) => array_map('intval', array_filter(explode('/', (string) $path), 'ctype_digit')))->all();
        $visible = array_values(array_unique([...$subIds, ...$ancestors]));
        $tree = Category::query()->where('finance_scope_id', $organization->id)
            ->where(fn ($query) => $query->whereIn('id', $categoryIds)->orWhereHas('subCategories', fn ($sub) => $sub->whereIn('id', $visible)))
            ->with(['subCategories' => fn ($query) => $query->whereIn('id', $visible)])->orderBy('name')->get();
        $tree->each(function ($category) use ($categoryIds, $subIds): void {
            $category->setAttribute('grantable', in_array((int) $category->id, $categoryIds, true));
            $category->subCategories->each(fn ($sub) => $sub->setAttribute('grantable', in_array((int) $sub->id, $subIds, true)));
        });

        return Inertia::render('Organizations/Roles', ['organization' => $organization->only('id', 'name', 'code', 'status'),
            'roles' => $roles, 'permissionGroups' => $groups, 'categoryTree' => $tree]);
    }

    public function store(Request $request, FinanceScope $organization, OrganizationRoleService $service): RedirectResponse
    {
        $service->create($request->user(), $organization, $request->all());

        return back()->with('success', __('lang.role_created'));
    }

    public function update(Request $request, FinanceScope $organization, Role $role, OrganizationRoleService $service): RedirectResponse
    {
        $service->update($request->user(), $organization, $role, $request->all());

        return back()->with('success', __('lang.role_updated'));
    }

    public function destroy(Request $request, FinanceScope $organization, Role $role, OrganizationRoleService $service): RedirectResponse
    {
        $service->delete($request->user(), $organization, $role);

        return back()->with('success', __('lang.role_deleted'));
    }
}
