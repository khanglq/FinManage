<?php

namespace App\Services\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Infrastructure\Auth\SpatiePermissionAssignments;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\IdentityTransactionPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OrganizationMembershipService
{
    public function version(FinanceScope $scope, FinanceScopeMember $membership): string
    {
        [$roles, $direct, $rolePermissions] = app(SpatiePermissionAssignments::class)->memberVersionAssignments($scope, (int) $membership->user_id);
        $roleCategories = DB::table('role_category_permissions')->whereIn('role_id', $roles)->orderBy('role_id')->orderBy('id')->get(['role_id', 'category_id', 'sub_category_id'])->toArray();

        return hash_hmac('sha256', json_encode([$scope->id, $membership->id, $membership->status, $membership->updated_at?->toISOString(), $roles, $direct, $rolePermissions, $roleCategories], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function changeRole(User $actor, FinanceScope $organization, FinanceScopeMember $membership, Role $role, string $version): void
    {
        DB::transaction(function () use ($actor, $organization, $membership, $role, $version): void {
            [$scope, $membership, $member] = $this->lockTarget($actor, $organization, $membership, $version);
            $guard = app(OrganizationMemberAccessGuard::class);
            $role = Role::query()->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($role->id);
            $guard->assertRoleDelegable($actor, $scope, $role);
            $this->assertExistingRolesDelegable($actor, $scope, $member);
            $this->assertManagersRemain($scope, $member, $role);
            $oldRoles = app(PermissionProvider::class)->roleIdsForUserInScope($member, $scope);
            $oldDirect = app(SpatiePermissionAssignments::class)->directPermissionNames($scope, $member);
            app(PermissionProvider::class)->replaceRole($member, $scope, $role->id);
            app(SpatiePermissionAssignments::class)->removeDirectPermissions($scope, $member);
            app(OrganizationAccessAudit::class)->record($scope, $actor, 'member.role_changed', targetUserId: (int) $member->id,
                roleId: (int) $role->id, details: ['previous_roles' => $oldRoles, 'previous_direct_permissions' => $oldDirect]);
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function remove(User $actor, FinanceScope $organization, FinanceScopeMember $membership, string $version): void
    {
        DB::transaction(function () use ($actor, $organization, $membership, $version): void {
            [$scope, $membership, $member] = $this->lockTarget($actor, $organization, $membership, $version);
            $this->assertExistingRolesDelegable($actor, $scope, $member);
            $this->assertManagersRemain($scope, $member, null);
            $oldRoles = app(PermissionProvider::class)->roleIdsForUserInScope($member, $scope);
            $oldDirect = app(SpatiePermissionAssignments::class)->directPermissionNames($scope, $member);
            $membership->update(['status' => 'removed', 'removed_at' => now()]);
            app(PermissionProvider::class)->removeRoles($member, $scope);
            app(SpatiePermissionAssignments::class)->removeDirectPermissions($scope, $member);
            app(OrganizationAccessAudit::class)->record($scope, $actor, 'member.removed', targetUserId: (int) $member->id,
                details: ['previous_roles' => $oldRoles, 'previous_direct_permissions' => $oldDirect]);
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    private function lockTarget(User $actor, FinanceScope $organization, FinanceScopeMember $membership, string $version): array
    {
        $scope = app(OrganizationMemberAccessGuard::class)->lock($actor, $organization, 'organizations.members.manage');
        $membership = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)->where('status', 'active')->lockForUpdate()->findOrFail($membership->id);
        $member = User::query()->lockForUpdate()->findOrFail($membership->user_id);
        if ((int) $member->id === (int) $scope->owner_user_id || (int) $member->id === (int) $actor->id) {
            throw ValidationException::withMessages(['member' => __('lang.role_in_use_cannot_change')]);
        }
        app(SpatiePermissionAssignments::class)->lockMemberAssignments($scope, $member);
        $roleIds = app(PermissionProvider::class)->roleIdsForUserInScope($member, $scope);
        Role::query()->whereKey($roleIds)->orderBy('id')->lockForUpdate()->get();
        app(SpatiePermissionAssignments::class)->lockRolePermissions($roleIds);
        DB::table('role_category_permissions')->whereIn('role_id', $roleIds)->orderBy('role_id')->orderBy('id')->lockForUpdate()->get();
        if (! hash_equals($this->version($scope, $membership), $version)) {
            throw ValidationException::withMessages(['member' => __('lang.invitation_changed_refresh')]);
        }

        return [$scope, $membership, $member];
    }

    private function assertExistingRolesDelegable(User $actor, FinanceScope $scope, User $member): void
    {
        $roleIds = app(PermissionProvider::class)->roleIdsForUserInScope($member, $scope);
        foreach (Role::query()->whereKey($roleIds)->orderBy('id')->lockForUpdate()->get() as $role) {
            app(OrganizationMemberAccessGuard::class)->assertRoleDelegable($actor, $scope, $role);
        }
        foreach (app(SpatiePermissionAssignments::class)->directPermissionNames($scope, $member) as $permission) {
            if (! app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission)) {
                throw ValidationException::withMessages(['member' => __('lang.role_permission_outside_scope')]);
            }
        }
    }

    private function assertManagersRemain(FinanceScope $scope, User $member, ?Role $newRole): void
    {
        $reader = app(ScopedPermissionReadLock::class);
        foreach (['organizations.members.manage', 'organizations.roles.manage', 'organizations.invitations.manage'] as $permission) {
            if (! $reader->allows($member, $scope, $permission) || ($newRole && $newRole->permissions()->where('name', $permission)->exists())) {
                continue;
            }
            $others = User::query()->where('status', 'active')->whereKeyNot($member->id)
                ->whereIn('id', FinanceScopeMember::query()->select('user_id')->where('finance_scope_id', $scope->id)->where('status', 'active'))
                ->orderBy('id')->lockForUpdate()->get();
            if (! $others->contains(fn (User $candidate): bool => $reader->allows($candidate, $scope, $permission))) {
                throw ValidationException::withMessages(['member' => __('lang.role_last_manager_blocked')]);
            }
        }
    }

}
