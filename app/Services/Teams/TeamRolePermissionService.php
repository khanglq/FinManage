<?php

namespace App\Services\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TeamRolePermissionService
{
    public function version(FinanceScope $team, Role $role): string
    {
        $ids = DB::table('role_has_permissions')->where('role_id', $role->id)->orderBy('permission_id')->pluck('permission_id')->all();
        return hash_hmac('sha256', json_encode([$team->id, $role->id, $ids], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function update(User $actor, FinanceScope $team, Role $role, array $permissions, string $version): void
    {
        app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($actor, $team, $role, $permissions, $version): void {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            abort_unless($team->type === FinanceScopeType::Team && $team->status === 'active', 404);
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $team->id, 'role');
            $active = User::query()->whereKey($actor->id)->where('status', 'active')->exists();
            $member = FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $actor->id)
                ->where('status', 'active')->lockForUpdate()->exists();
            $reader = app(ScopedPermissionReadLock::class);
            abort_unless($active && $member && $reader->allows($actor, $team, 'teams.members.manage'), 403);

            $role = Role::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($role->id);
            $actorRoleIds = app(PermissionProvider::class)->roleIdsForUserInScope($actor, $team);
            if ($role->name === 'team-owner' || in_array((int) $role->id, $actorRoleIds, true)) {
                throw ValidationException::withMessages(['role' => __('lang.role_in_use_cannot_change')]);
            }
            DB::table('role_has_permissions')->where('role_id', $role->id)->orderBy('permission_id')->lockForUpdate()->get();
            if (! hash_equals($this->version($team, $role), $version)) {
                throw ValidationException::withMessages(['role' => __('lang.team_role_changed_refresh')]);
            }
            $allowed = app(TeamScopeService::class)->assignablePermissionKeys();
            $current = $role->permissions()->pluck('name')->all();
            foreach (array_unique([...$current, ...$permissions]) as $permission) {
                if (! in_array($permission, $allowed, true) || ! $reader->allows($actor, $team, $permission)) {
                    throw ValidationException::withMessages(['permissions' => __('lang.role_delegation_exceeds_permissions')]);
                }
            }
            $role->syncPermissions($permissions);
        });
    }
}
