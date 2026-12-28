<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\Role;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SystemUserManagerGuard
{
    private const PERMISSIONS = ['settings.roles.manage', 'settings.users.manage'];

    public function lock(): void
    {
        DB::table('permissions')->whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->orderBy('id')->lockForUpdate()->get();
    }

    public function assertManagersRemain(User $target, string $nextStatus, ?array $nextRoleIds): void
    {
        if ($target->status !== 'active') return;
        $currentRoleIds = DB::table('model_has_roles')->where('model_type', $target->getMorphClass())
            ->where('model_id', $target->id)->where('finance_scope_id', 0)->pluck('role_id')->all();
        foreach (self::PERMISSIONS as $permission) {
            $permissionId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');
            if (! $permissionId || ! $this->hasPermission($target, $currentRoleIds, (int) $permissionId)) continue;
            if ($nextStatus === 'active' && $this->hasPermission($target, $nextRoleIds ?? $currentRoleIds, (int) $permissionId)) continue;
            if (! $this->anotherActiveManagerExists($target, (int) $permissionId)) {
                $field = $nextStatus !== 'active' ? 'status' : 'roles';
                throw ValidationException::withMessages([$field => __('lang.role_last_manager_blocked')]);
            }
        }
    }

    public function assertDelegable(User $actor, array $roleIds, array $existingRoleIds = []): void
    {
        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
        $lockedRoles = DB::table('roles')->whereIn('id', $roleIds)->orderBy('id')->lockForUpdate()
            ->get(['id', 'finance_scope_id', 'project_id', 'guard_name']);
        if ($lockedRoles->count() !== count($roleIds) || $lockedRoles->contains(fn ($role) =>
            $role->finance_scope_id !== null || $role->project_id !== null || $role->guard_name !== 'web')) {
            throw ValidationException::withMessages(['roles' => __('lang.role_scope_mismatch')]);
        }
        $newRoleIds = array_values(array_diff(array_map('intval', $roleIds), array_map('intval', $existingRoleIds)));
        DB::table('role_has_permissions')->whereIn('role_id', $newRoleIds)->orderBy('role_id')->orderBy('permission_id')->lockForUpdate()->get();
        $permissions = DB::table('role_has_permissions')->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->whereIn('role_has_permissions.role_id', $newRoleIds)->where('permissions.guard_name', 'web')->distinct()->pluck('permissions.name');
        foreach ($permissions as $permission) {
            if (! app(ScopedPermissionReadLock::class)->allowsInSystem($actor, $permission)) {
                throw ValidationException::withMessages(['roles' => __('lang.role_delegation_exceeds_permissions')]);
            }
        }
    }

    public function assertRoleChangePreservesManagers(Role $role, array $nextPermissions): void
    {
        foreach (self::PERMISSIONS as $permission) {
            if (in_array($permission, $nextPermissions, true)) continue;
            $permissionId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');
            if (! $permissionId || ! DB::table('role_has_permissions')->where('role_id', $role->id)->where('permission_id', $permissionId)->exists()) continue;
            if ($this->activeManagerExists((int) $permissionId, null) && ! $this->activeManagerExists((int) $permissionId, (int) $role->id)) {
                throw ValidationException::withMessages(['role' => __('lang.role_last_manager_blocked')]);
            }
        }
    }

    private function activeManagerExists(int $permissionId, ?int $excludedRole): bool
    {
        $modelType = (new User)->getMorphClass();
        return DB::table('users')->where('status', 'active')->whereNull('deleted_at')
            ->where(function ($query) use ($permissionId, $excludedRole, $modelType): void {
                $query->whereExists(function ($q) use ($permissionId, $excludedRole, $modelType): void {
                    $q->selectRaw('1')->from('model_has_roles as assignment')
                        ->join('role_has_permissions as grant', 'grant.role_id', '=', 'assignment.role_id')
                        ->whereColumn('assignment.model_id', 'users.id')->where('assignment.model_type', $modelType)
                        ->where('assignment.finance_scope_id', 0)->where('grant.permission_id', $permissionId);
                    if ($excludedRole !== null) $q->where('assignment.role_id', '!=', $excludedRole);
                })->orWhereExists(function ($q) use ($permissionId, $modelType): void {
                    $q->selectRaw('1')->from('model_has_permissions as grant')->whereColumn('grant.model_id', 'users.id')
                        ->where('grant.model_type', $modelType)->where('grant.finance_scope_id', 0)->where('grant.permission_id', $permissionId);
                });
            })->exists();
    }

    private function hasPermission(User $target, array $roleIds, int $permissionId): bool
    {
        $direct = DB::table('model_has_permissions')->where('model_type', $target->getMorphClass())->where('model_id', $target->id)
            ->where('finance_scope_id', 0)->where('permission_id', $permissionId)->exists();
        return $direct || DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->where('permission_id', $permissionId)->exists();
    }

    private function anotherActiveManagerExists(User $target, int $permissionId): bool
    {
        $users = DB::table('users')->where('status', 'active')->whereNull('deleted_at')->where('id', '!=', $target->id);
        return $users->where(function ($query) use ($target, $permissionId): void {
            $query->whereExists(function ($q) use ($target, $permissionId): void {
                $q->selectRaw('1')->from('model_has_roles as assignment')
                    ->join('role_has_permissions as grant', 'grant.role_id', '=', 'assignment.role_id')
                    ->whereColumn('assignment.model_id', 'users.id')->where('assignment.model_type', $target->getMorphClass())
                    ->where('assignment.finance_scope_id', 0)->where('grant.permission_id', $permissionId);
            })->orWhereExists(function ($q) use ($target, $permissionId): void {
                $q->selectRaw('1')->from('model_has_permissions as grant')
                    ->whereColumn('grant.model_id', 'users.id')->where('grant.model_type', $target->getMorphClass())
                    ->where('grant.finance_scope_id', 0)->where('grant.permission_id', $permissionId);
            });
        })->exists();
    }
}
