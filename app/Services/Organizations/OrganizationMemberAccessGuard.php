<?php

namespace App\Services\Organizations;

use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Call within the same transaction as the membership or invitation write. */
final class OrganizationMemberAccessGuard
{
    public function lock(User $actor, FinanceScope $organization, string $permission): FinanceScope
    {
        $organization = FinanceScope::query()->lockForUpdate()->findOrFail($organization->id);
        $this->assertActive($organization);
        app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $organization->id, 'member');
        $active = User::query()->whereKey($actor->id)->where('status', 'active')->exists();
        $member = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
        abort_unless($active && $member && app(ScopedPermissionReadLock::class)->allows($actor, $organization, $permission), 403);

        return $organization;
    }

    public function assertActive(FinanceScope $organization): void
    {
        abort_unless($organization->type === FinanceScopeType::Organization && $organization->status === 'active', 404);
    }

    public function assertInvitationAvailable(FinanceScope $organization): void
    {
        if ($organization->type !== FinanceScopeType::Organization || $organization->status !== 'active') {
            throw ValidationException::withMessages(['invitation' => __('lang.organization_invitation_scope_unavailable')]);
        }
    }

    public function assertRoleDelegable(User $actor, FinanceScope $organization, Role $role): void
    {
        $role = Role::query()->lockForUpdate()->findOrFail($role->id);
        if ((int) $role->finance_scope_id !== (int) $organization->id || $role->name === 'organization-owner' || $role->is_system) {
            throw ValidationException::withMessages(['role_id' => __('lang.invitation_role_invalid')]);
        }
        DB::table('role_has_permissions')->where('role_id', $role->id)->orderBy('permission_id')->lockForUpdate()->get();
        foreach ($role->permissions()->pluck('name') as $permission) {
            if (! app(ScopedPermissionReadLock::class)->allows($actor, $organization, $permission)) {
                throw ValidationException::withMessages(['role_id' => __('lang.role_delegation_exceeds_permissions')]);
            }
        }
        $selection = app(CategoryScopeService::class)->forUser($actor, FinanceContext::organization($organization));
        foreach ($role->categoryPermissions()->lockForUpdate()->get() as $grant) {
            $allowed = $grant->category_id ? $selection->categoryIds() : $selection->allowedSubCategoryIds();
            if (! in_array((int) ($grant->category_id ?: $grant->sub_category_id), $allowed, true)) {
                throw ValidationException::withMessages(['role_id' => __('lang.role_delegation_exceeds_categories')]);
            }
        }
    }
}
