<?php

namespace App\Services\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Infrastructure\Auth\SpatiePermissionAssignments;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Auth\RolePermissionService;
use App\Services\Scopes\IdentityTransactionPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OrganizationRoleService
{
    public function create(User $actor, FinanceScope $organization, array $input): Role
    {
        return DB::transaction(function () use ($actor, $organization, $input): Role {
            $scope = app(OrganizationMemberAccessGuard::class)->lock($actor, $organization, 'organizations.roles.manage');
            $data = $this->validatedDelegation($actor, $scope, $input);

            $role = Role::create([
                'finance_scope_id' => $scope->id, 'project_id' => null, 'name' => $data['name'],
                'slug' => 'organization-'.$scope->id.'-'.$data['name'], 'guard_name' => 'web',
                'display_name' => $data['display_name'], 'description' => $data['description'] ?? null, 'is_system' => false,
            ]);
            $role->syncPermissions($data['permissions'] ?? []);
            app(RolePermissionService::class)->syncCategoryScope($role, $data['category_scope'] ?? []);
            app(OrganizationAccessAudit::class)->record($scope, $actor, 'role.created', roleId: (int) $role->id,
                details: ['name' => $role->name, 'permissions' => $data['permissions'] ?? [], 'category_scope' => $data['category_scope'] ?? []]);

            return $role->refresh();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function update(User $actor, FinanceScope $organization, Role $role, array $input): Role
    {
        return DB::transaction(function () use ($actor, $organization, $role, $input): Role {
            $guard = app(OrganizationMemberAccessGuard::class);
            $scope = $guard->lock($actor, $organization, 'organizations.roles.manage');
            $role = Role::query()->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($role->id);
            $guard->assertRoleDelegable($actor, $scope, $role);
            $this->assertNotOwnRole($actor, $scope, $role);
            if (FinanceScopeInvitation::query()->where('role_id', $role->id)->where('status', 'pending')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['role' => __('lang.role_in_use_cannot_change')]);
            }
            $data = $this->validatedDelegation($actor, $scope, $input, $role);
            $before = ['name' => $role->name, 'permissions' => $role->permissions()->pluck('name')->all(),
                'category_scope' => $role->categoryPermissions()->get(['category_id', 'sub_category_id'])->toArray()];
            $role->update(['name' => $data['name'], 'slug' => 'organization-'.$scope->id.'-'.$data['name'],
                'display_name' => $data['display_name'], 'description' => $data['description'] ?? null]);
            $role->syncPermissions($data['permissions'] ?? []);
            app(RolePermissionService::class)->syncCategoryScope($role, $data['category_scope'] ?? []);
            app(OrganizationAccessAudit::class)->record($scope, $actor, 'role.updated', roleId: (int) $role->id,
                details: ['before' => $before, 'after' => $data]);

            return $role->refresh();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function delete(User $actor, FinanceScope $organization, Role $role): void
    {
        DB::transaction(function () use ($actor, $organization, $role): void {
            $guard = app(OrganizationMemberAccessGuard::class);
            $scope = $guard->lock($actor, $organization, 'organizations.roles.manage');
            $role = Role::query()->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($role->id);
            $guard->assertRoleDelegable($actor, $scope, $role);
            $this->assertNotOwnRole($actor, $scope, $role);
            if (app(SpatiePermissionAssignments::class)->roleHasAssignmentsForUpdate($role)
                || FinanceScopeInvitation::query()->where('role_id', $role->id)->where('status', 'pending')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['role' => __('lang.role_in_use_cannot_change')]);
            }
            app(OrganizationAccessAudit::class)->record($scope, $actor, 'role.deleted', roleId: (int) $role->id,
                details: ['name' => $role->name, 'permissions' => $role->permissions()->pluck('name')->all(),
                    'category_scope' => $role->categoryPermissions()->get(['category_id', 'sub_category_id'])->toArray()]);
            $role->delete();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    private function assertNotOwnRole(User $actor, FinanceScope $scope, Role $role): void
    {
        if (in_array((int) $role->id, array_map('intval', app(PermissionProvider::class)->roleIdsForUserInScope($actor, $scope)), true)) {
            throw ValidationException::withMessages(['role' => __('lang.role_in_use_cannot_change')]);
        }
    }

    private function validatedDelegation(User $actor, FinanceScope $scope, array $input, ?Role $role = null): array
    {
        $unique = Rule::unique('roles', 'name')->where(fn ($query) => $query->where('finance_scope_id', $scope->id)->where('guard_name', 'web'));
        if ($role) {
            $unique->ignore($role->id);
        }
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:125', 'regex:/^[a-z0-9_.-]+$/', Rule::notIn(['organization-owner']), $unique],
            'display_name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string'],
            'permissions' => ['array'], 'permissions.*' => ['required', 'string'],
            'category_scope' => ['array'], 'category_scope.*.type' => ['required', Rule::in(['category', 'sub_category'])],
            'category_scope.*.id' => ['required', 'integer'],
        ])->validate();
        foreach ($data['permissions'] ?? [] as $permission) {
            if (! app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission)) {
                throw ValidationException::withMessages(['permissions' => __('lang.role_permission_outside_scope')]);
            }
        }
        $selection = app(CategoryScopeService::class)->forUser($actor, FinanceContext::organization($scope));
        foreach ($data['category_scope'] ?? [] as $node) {
            $allowed = $node['type'] === 'category' ? $selection->categoryIds() : $selection->allowedSubCategoryIds();
            if (! in_array((int) $node['id'], $allowed, true)) {
                throw ValidationException::withMessages(['category_scope' => __('lang.sub_category_out_of_scope')]);
            }
        }

        return $data;
    }
}
