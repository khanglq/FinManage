<?php

namespace App\Infrastructure\Auth;

use App\Models\FinanceScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Current, locked Spatie grants; callers must still apply the normal policy. */
final class ScopedPermissionReadLock
{
    public function allows(User $user, FinanceScope $scope, string $permission): bool
    {
        return $this->allowsForScopeId($user, (int) $scope->id, $permission);
    }

    public function allowsInSystem(User $user, string $permission): bool
    {
        return $this->allowsForScopeId($user, 0, $permission);
    }

    private function allowsForScopeId(User $user, int $scopeId, string $permission): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Permission rows can only be locked inside a transaction.');
        }

        $permissionRow = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')
            ->sharedLock()->first();
        if (! $permissionRow) {
            return false;
        }

        $assignments = DB::table('model_has_roles')->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->id)->where('finance_scope_id', $scopeId)
            ->orderBy('role_id')->lockForUpdate()->get();
        $roleIds = $assignments->pluck('role_id')->all();
        $roles = DB::table('roles')->whereIn('id', $roleIds)->where('guard_name', 'web')
            ->where(fn ($query) => $query->whereNull('finance_scope_id')->orWhere('finance_scope_id', $scopeId))
            ->orderBy('id')->lockForUpdate()->get(['id']);
        $roleGrant = DB::table('role_has_permissions')->whereIn('role_id', $roles->pluck('id')->all())
            ->where('permission_id', $permissionRow->id)->orderBy('role_id')->lockForUpdate()->first();
        $directGrant = DB::table('model_has_permissions')->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->id)->where('finance_scope_id', $scopeId)
            ->where('permission_id', $permissionRow->id)->lockForUpdate()->first();

        return $roleGrant !== null || $directGrant !== null;
    }
}
