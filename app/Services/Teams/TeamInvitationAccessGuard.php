<?php

namespace App\Services\Teams;

use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TeamInvitationAccessGuard
{
    public function lock(User $actor, FinanceScope $team): FinanceScope
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Team invitation locks require a caller-owned transaction.');
        }
        app(ScopeWriteFence::class)->run([(int) $team->id], static fn () => null);
        $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
        $this->assertActive($team);
        app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $team->id, 'role_key');
        $active = User::query()->whereKey($actor->id)->where('status', 'active')->exists();
        $member = FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $actor->id)
            ->where('status', 'active')->lockForUpdate()->exists();
        abort_unless($active && $member && app(ScopedPermissionReadLock::class)->allows($actor, $team, 'teams.invitations.manage'), 403);

        return $team;
    }

    public function assertActive(FinanceScope $team): void
    {
        abort_unless($team->type === FinanceScopeType::Team && $team->status === 'active', 404);
    }

    public function assertRoleDelegable(User $actor, FinanceScope $team, Role $role): void
    {
        if ($role->name === 'team-owner') {
            throw ValidationException::withMessages(['role_key' => __('lang.invitation_owner_role_forbidden')]);
        }
        foreach ($role->permissions()->pluck('name') as $permission) {
            if (! app(ScopedPermissionReadLock::class)->allows($actor, $team, $permission)) {
                throw ValidationException::withMessages(['role_key' => __('lang.role_delegation_exceeds_permissions')]);
            }
        }
        $selection = app(CategoryScopeService::class)->forUser($actor, FinanceContext::team($team));
        foreach ($role->categoryPermissions()->lockForUpdate()->get() as $grant) {
            $allowed = $grant->category_id ? $selection->categoryIds() : $selection->allowedSubCategoryIds();
            if (! in_array((int) ($grant->category_id ?: $grant->sub_category_id), $allowed, true)) {
                throw ValidationException::withMessages(['role_key' => __('lang.role_delegation_exceeds_categories')]);
            }
        }
    }
}
