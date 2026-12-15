<?php

namespace App\Http\Controllers;

use App\Http\Requests\Roles\StoreRoleRequest;
use App\Http\Requests\Roles\UpdateRoleRequest;
use App\Models\Role;
use App\Services\Auth\PermissionCatalog;
use App\Services\Auth\RolePermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RoleController extends Controller
{
    public function __construct(
        private readonly PermissionCatalog $permissionCatalog,
        private readonly RolePermissionService $rolePermissionService,
    ) {}

    public function index(): Response
    {
        return Inertia::render('Settings/Roles', [
            'roles' => Role::query()
                ->whereNull('project_id')
                ->whereNull('finance_scope_id')
                ->with('permissions')
                ->orderBy('display_name')
                ->get()
                ->map(fn (Role $role): array => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'display_name' => $role->display_name,
                    'description' => $role->description,
                    'is_system' => $role->is_system,
                    'permissions' => $role->permissions->pluck('name')->values(),
                    'category_scope' => [],
                ]),
            'permissionGroups' => $this->permissionCatalog->groups(),
            'categoryTree' => [],
        ]);
    }

    public function store(StoreRoleRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $this->assertSystemRoleHasNoCategoryScope($data);
        $this->rolePermissionService->create($data);

        return back()->with('success', __('lang.role_created'));
    }

    public function update(UpdateRoleRequest $request, Role $role): RedirectResponse
    {
        $this->authorizeGlobalRole($role);
        $data = $request->validated();
        $this->assertSystemRoleHasNoCategoryScope($data);
        $this->rolePermissionService->update($role, $data);

        return back()->with('success', __('lang.role_updated'));
    }

    public function destroy(Role $role): RedirectResponse
    {
        $this->authorizeGlobalRole($role);
        $this->rolePermissionService->delete($role);

        return back()->with('success', __('lang.role_deleted'));
    }

    private function authorizeGlobalRole(Role $role): void
    {
        abort_unless($role->project_id === null && $role->finance_scope_id === null, 404);
    }

    private function assertSystemRoleHasNoCategoryScope(array $data): void
    {
        if (! empty($data['category_scope'])) {
            throw ValidationException::withMessages(['category_scope' => __('lang.sub_category_out_of_scope')]);
        }
    }
}
