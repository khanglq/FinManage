<?php

namespace App\Services\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Infrastructure\Auth\SpatiePermissionAssignments;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Organizations\OrganizationAccessAudit;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

final class TeamMemberRoleService
{
    public function version(FinanceScope $team, FinanceScopeMember $membership): string
    {
        [$roles, $direct, $permissions] = app(SpatiePermissionAssignments::class)
            ->memberVersionAssignments($team, (int) $membership->user_id);
        $categories = DB::table('role_category_permissions')->whereIn('role_id', $roles)
            ->orderBy('role_id')->orderBy('id')->get(['role_id', 'category_id', 'sub_category_id'])->toArray();

        return hash_hmac('sha256', json_encode([
            $team->id, $membership->id, $membership->status, $membership->updated_at?->toISOString(),
            $roles, $direct, $permissions, $categories,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function change(User $actor, FinanceScope $team, User $member, int $oldRoleId, int $newRoleId, string $version): void
    {
        app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($actor, $team, $member, $oldRoleId, $newRoleId, $version): void {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            abort_unless($team->type === FinanceScopeType::Team && $team->status === 'active', 404);
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $team->id, 'member');
            $reader = app(ScopedPermissionReadLock::class);
            $actorActive = User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->exists();
            $actorMember = FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $actor->id)
                ->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($actorActive && $actorMember && $reader->allows($actor, $team, 'teams.members.manage'), 403);
            $member = User::query()->whereKey($member->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $membership = FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $member->id)
                ->where('status', 'active')->lockForUpdate()->firstOrFail();
            if ((int) $team->owner_user_id === (int) $member->id || (int) $actor->id === (int) $member->id) {
                throw ValidationException::withMessages(['member' => __('lang.role_in_use_cannot_change')]);
            }
            $assignments = app(SpatiePermissionAssignments::class);
            $assignments->lockMemberAssignments($team, $member);
            $roleIds = app(PermissionProvider::class)->roleIdsForUserInScope($member, $team);
            $allIds = array_values(array_unique([...$roleIds, $oldRoleId, $newRoleId]));
            sort($allIds);
            $roles = Role::query()->where('finance_scope_id', $team->id)->where('guard_name', 'web')
                ->whereIn('id', $allIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $assignments->lockRolePermissions($allIds);
            DB::table('role_category_permissions')->whereIn('role_id', $allIds)->orderBy('role_id')->orderBy('id')->lockForUpdate()->get();
            if (! hash_equals($this->version($team, $membership), $version)) {
                throw ValidationException::withMessages(['member' => __('lang.team_role_changed_refresh')]);
            }
            if (! isset($roles[$oldRoleId], $roles[$newRoleId]) || ! in_array($oldRoleId, $roleIds, true)
                || in_array($newRoleId, $roleIds, true) || $roles[$oldRoleId]->name === 'team-owner' || $roles[$newRoleId]->name === 'team-owner') {
                throw ValidationException::withMessages(['role' => __('lang.role_scope_mismatch')]);
            }
            $guard = app(TeamInvitationAccessGuard::class);
            $guard->assertRoleDelegable($actor, $team, $roles[$oldRoleId]);
            $guard->assertRoleDelegable($actor, $team, $roles[$newRoleId]);

            $managerPermissions = ['teams.members.manage', 'teams.invitations.manage'];
            $previousManagers = [];
            foreach ($managerPermissions as $permission) {
                $previousManagers[$permission] = $reader->allows($member, $team, $permission);
            }
            $affected = $this->affectedReviews($team, $member);
            $updated = DB::table('model_has_roles')->where('finance_scope_id', $team->id)
                ->where('model_type', $member->getMorphClass())->where('model_id', $member->id)
                ->where('role_id', $oldRoleId)->update(['role_id' => $newRoleId]);
            if ($updated !== 1) {
                throw ValidationException::withMessages(['member' => __('lang.team_role_changed_refresh')]);
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $member->unsetRelation('roles');
            $member->unsetRelation('permissions');
            $activeMembers = User::query()->where('status', 'active')->whereIn('id', FinanceScopeMember::query()
                ->select('user_id')->where('finance_scope_id', $team->id)->where('status', 'active'))
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($previousManagers as $permission => $wasManager) {
                if ($wasManager && ! $activeMembers->contains(fn (User $user): bool => $reader->allows($user, $team, $permission))) {
                    throw ValidationException::withMessages(['member' => __('lang.role_last_manager_blocked')]);
                }
            }
            foreach ($affected as $review) {
                if (! $activeMembers->contains(fn (User $user): bool => $this->canReview($team, $user, $review))) {
                    $message = $review['permission'] === 'teams.settlements.confirm'
                        ? 'lang.team_settlement_reviewer_required'
                        : 'lang.team_contribution_reviewer_required';
                    throw ValidationException::withMessages(['member' => __($message)]);
                }
            }
            app(OrganizationAccessAudit::class)->record($team, $actor, 'member.role_changed', targetUserId: (int) $member->id,
                roleId: $newRoleId, details: ['previous_role_id' => $oldRoleId]);
        });
    }

    /** @return list<array{permission:string,initiator:int,leaf:int}> */
    private function affectedReviews(FinanceScope $team, User $member): array
    {
        $contributions = DB::table('team_contributions as contribution')
            ->join('finance_operations as operation', 'operation.id', '=', 'contribution.finance_operation_id')
            ->join('finance_operation_transactions as link', function ($join): void {
                $join->on('link.finance_operation_id', '=', 'operation.id')->where('link.role', '=', 'team_inflow');
            })->join('transactions as ledger', 'ledger.id', '=', 'link.transaction_id')
            ->where('contribution.finance_scope_id', $team->id)->where('operation.status', 'pending_confirmation')
            ->select('contribution.contributor_user_id as initiator', 'ledger.sub_category_id as leaf')->get();
        $payments = DB::table('team_settlement_payments as payment')
            ->join('transactions as ledger', 'ledger.id', '=', 'payment.team_payment_transaction_id')
            ->where('payment.finance_scope_id', $team->id)->where('payment.status', 'pending_confirmation')
            ->select('payment.initiated_by_user_id as initiator', 'ledger.sub_category_id as leaf')->get();
        $affected = [];
        foreach ([['teams.contributions.confirm', $contributions], ['teams.settlements.confirm', $payments]] as [$permission, $rows]) {
            foreach ($rows as $row) {
                $review = ['permission' => $permission, 'initiator' => (int) $row->initiator, 'leaf' => (int) $row->leaf];
                if ($this->canReview($team, $member, $review)) $affected[] = $review;
            }
        }
        return $affected;
    }

    private function canReview(FinanceScope $team, User $user, array $review): bool
    {
        return (int) $user->id !== $review['initiator'] && $review['leaf'] > 0
            && app(ScopedPermissionReadLock::class)->allows($user, $team, $review['permission'])
            && app(CategoryScopeService::class)->includingArchived()->allowsSubCategory($user, $review['leaf'], FinanceContext::team($team));
    }
}
