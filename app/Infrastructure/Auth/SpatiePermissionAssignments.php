<?php

namespace App\Infrastructure\Auth;

use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/** Spatie assignment storage queries shared by permission reconciliation and locking. */
final class SpatiePermissionAssignments
{
    public function memberVersionAssignments(FinanceScope $scope, int $userId): array
    {
        $roles = DB::table('model_has_roles')->where('finance_scope_id', $scope->id)->where('model_type', (new User)->getMorphClass())
            ->where('model_id', $userId)->orderBy('role_id')->pluck('role_id')->all();
        $direct = DB::table('model_has_permissions')->where('finance_scope_id', $scope->id)->where('model_type', (new User)->getMorphClass())
            ->where('model_id', $userId)->orderBy('permission_id')->pluck('permission_id')->all();
        $rolePermissions = DB::table('role_has_permissions')->whereIn('role_id', $roles)->orderBy('role_id')->orderBy('permission_id')->get(['role_id', 'permission_id'])->toArray();

        return [$roles, $direct, $rolePermissions];
    }

    public function lockMemberAssignments(FinanceScope $scope, User $member): void
    {
        DB::table('model_has_roles')->where('finance_scope_id', $scope->id)->where('model_type', $member->getMorphClass())->where('model_id', $member->id)->orderBy('role_id')->lockForUpdate()->get();
        DB::table('model_has_permissions')->where('finance_scope_id', $scope->id)->where('model_type', $member->getMorphClass())->where('model_id', $member->id)->orderBy('permission_id')->lockForUpdate()->get();
    }

    public function lockRolePermissions(array $roleIds): void
    {
        DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->orderBy('role_id')->orderBy('permission_id')->lockForUpdate()->get();
    }

    public function directPermissionNames(FinanceScope $scope, User $member): array
    {
        return DB::table('model_has_permissions')->join('permissions', 'permissions.id', '=', 'model_has_permissions.permission_id')
            ->where('model_has_permissions.finance_scope_id', $scope->id)->where('model_has_permissions.model_type', $member->getMorphClass())
            ->where('model_has_permissions.model_id', $member->id)->orderBy('permissions.id')->pluck('permissions.name')->all();
    }

    public function removeDirectPermissions(FinanceScope $scope, User $member): void
    {
        DB::table('model_has_permissions')->where('finance_scope_id', $scope->id)->where('model_type', $member->getMorphClass())->where('model_id', $member->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $member->unsetRelation('permissions');
    }

    public function roleHasAssignmentsForUpdate(Role $role): bool
    {
        return DB::table('model_has_roles')->where('role_id', $role->id)->lockForUpdate()->exists();
    }

    public function roleAssignees(FinanceScope $scope, Role $role, User $user): array
    {
        return DB::table('model_has_roles')->where('finance_scope_id', $scope->id)
            ->where('role_id', $role->id)->where('model_type', $user->getMorphClass())
            ->pluck('model_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function rolesForSnapshot(User $actor, int $scopeId): Builder
    {
        return DB::table('model_has_roles')
            ->where('model_type', $actor->getMorphClass())->where('model_id', $actor->id)
            ->whereIn('finance_scope_id', [0, $scopeId])->orderBy('finance_scope_id')->orderBy('role_id');
    }

    public function directPermissionsForSnapshot(User $actor, int $scopeId): Builder
    {
        return DB::table('model_has_permissions')
            ->where('model_type', $actor->getMorphClass())->where('model_id', $actor->id)
            ->whereIn('finance_scope_id', [0, $scopeId])->orderBy('finance_scope_id')->orderBy('permission_id');
    }

    public function projectMemberAssignments(FinanceScope $scope): Collection
    {
        return DB::table('model_has_roles as assignment')
            ->join('roles', 'roles.id', '=', 'assignment.role_id')
            ->join('users', 'users.id', '=', 'assignment.model_id')
            ->leftJoin('finance_scope_members as member', function ($join): void {
                $join->on('member.finance_scope_id', '=', 'assignment.finance_scope_id')
                    ->on('member.user_id', '=', 'assignment.model_id');
            })
            ->where('assignment.finance_scope_id', $scope->id)
            ->where('roles.finance_scope_id', $scope->id)
            ->where('assignment.model_type', (new User)->getMorphClass())
            ->where('users.status', 'active')
            ->select('assignment.model_id', 'member.id as membership_id', 'member.status')
            ->distinct()->orderBy('assignment.model_id')->get();
    }
}
