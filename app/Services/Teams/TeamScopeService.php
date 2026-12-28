<?php

namespace App\Services\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Services\Scopes\BusinessTimezone;
use App\Services\Scopes\ScopeWriteFence;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TeamScopeService
{
    public function __construct(private readonly PermissionProvider $permissions) {}

    public function createTeam(User $creator, array $data): FinanceScope
    {
        $explicitCode = trim((string) ($data['code'] ?? ''));
        $generated = $explicitCode === '';
        if (! $generated && (! preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $explicitCode) || ctype_digit($explicitCode) || strtolower($explicitCode) === 'create')) {
            throw ValidationException::withMessages(['code' => __('lang.team_code_invalid')]);
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $slug = Str::slug((string) $data['name']);
            $code = $generated
                ? 'team-'.($slug === '' ? 'workspace' : substr($slug, 0, 75)).'-'.Str::lower(Str::random(8))
                : Str::lower($explicitCode);
            if ($this->teamCodeExists($code)) {
                if ($generated) {
                    continue;
                }
                throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => __('lang.team_code')])]);
            }

            try {
                return DB::transaction(function () use ($creator, $data, $code): FinanceScope {
                    $team = FinanceScope::query()->create([
                        'type' => FinanceScopeType::Team,
                        'parent_scope_id' => null,
                        'owner_user_id' => $creator->id,
                        'created_by_user_id' => $creator->id,
                        'name' => $data['name'],
                        'code' => $code,
                        'status' => 'active',
                        'currency_code' => app(\App\Services\Finance\CurrencyCatalog::class)->forNewScope($data['currency'] ?? null),
                        'business_timezone' => app(BusinessTimezone::class)->forNewScope($data['business_timezone'] ?? null),
                        'metadata' => array_filter([
                            'description' => $data['description'] ?? null,
                        ]),
                    ]);

                    $this->addAcceptedMember($team, $creator, 'team-owner');
                    foreach (['team-admin', 'team-treasurer', 'team-member'] as $roleKey) {
                        $this->roleForKey($team, $roleKey);
                    }

                    return $team->refresh();
                });
            } catch (QueryException $exception) {
                $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());
                if (in_array($state, ['23000', '23505'], true) && $this->teamCodeExists($code)) {
                    if ($generated) {
                        continue;
                    }
                    throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => __('lang.team_code')])]);
                }
                throw $exception;
            }
        }

        throw ValidationException::withMessages(['code' => __('lang.team_code_generation_failed')]);
    }

    private function teamCodeExists(string $code): bool
    {
        return FinanceScope::withTrashed()->where('type', FinanceScopeType::Team->value)
            ->whereRaw('LOWER(TRIM(code)) = ?', [Str::lower($code)])->exists();
    }

    public function addAcceptedMember(
        FinanceScope $team,
        User $member,
        string $roleKey = 'team-member',
    ): FinanceScopeMember {
        $this->assertTeam($team);

        return app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($team, $member, $roleKey): FinanceScopeMember {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            $this->assertTeam($team);
            abort_unless($team->status === 'active', 404);
            // Personal settings changes lock the owner before validating new memberships.
            User::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
            $membership = FinanceScopeMember::query()
                ->where('finance_scope_id', $team->id)
                ->where('user_id', $member->id)
                ->first();

            if ($membership) {
                $membership->update([
                    'status' => 'active',
                    'joined_at' => $membership->joined_at ?? now(),
                    'removed_at' => null,
                ]);
            } else {
                $membership = FinanceScopeMember::query()->create([
                    'finance_scope_id' => $team->id,
                    'user_id' => $member->id,
                    'status' => 'active',
                    'joined_at' => now(),
                ]);
            }

            $role = $this->roleForKey($team, $roleKey);
            if ($this->permissions->hasRoleAssignment($member, $team)) {
                $this->permissions->replaceRole($member, $team, $role->id);
            } else {
                $this->permissions->assignRole($member, $team, $role->id);
            }

            return $membership->refresh();
        });
    }

    public function roleForKey(FinanceScope $team, string $roleKey): Role
    {
        $this->assertTeam($team);
        $definition = $this->roleDefinition($roleKey);

        $role = Role::query()->firstOrCreate(
            [
                'finance_scope_id' => $team->id,
                'name' => $roleKey,
                'guard_name' => 'web',
            ],
            [
                'project_id' => null,
                'slug' => "team-{$team->id}-{$roleKey}",
                'display_name' => $definition['display_name'],
                'description' => $definition['description'],
                'is_system' => false,
            ],
        );

        if ($role->wasRecentlyCreated) {
            $role->givePermissionTo($definition['permissions']);
        }

        return $role->refresh();
    }

    /** @return list<string> */
    public function assignablePermissionKeys(): array
    {
        return $this->roleDefinition('team-owner')['permissions'];
    }

    public function removeMember(FinanceScope $team, User $member, User $actor): void
    {
        $this->assertTeam($team);

        app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($team, $member, $actor): void {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            $this->assertTeam($team);
            abort_unless($team->status === 'active', 404);
            abort_if((int) $team->owner_user_id === (int) $member->id, 422, __('lang.team_owner_cannot_remove'));
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $team->id, 'member');
            $actorActive = User::query()->whereKey($actor->id)->where('status', 'active')->exists();
            $actorMember = FinanceScopeMember::query()->where('finance_scope_id', $team->id)
                ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($actorActive && $actorMember && app(ScopedPermissionReadLock::class)->allows($actor, $team, 'teams.members.manage'), 403);
            $membership = FinanceScopeMember::query()
                ->where('finance_scope_id', $team->id)
                ->where('user_id', $member->id)
                ->where('status', 'active')
                ->lockForUpdate()->firstOrFail();
            $membership->update(['status' => 'removed', 'removed_at' => now()]);

            $this->permissions->removeRoles($member, $team);
        });
    }

    private function assertTeam(FinanceScope $scope): void
    {
        $type = $scope->type instanceof FinanceScopeType ? $scope->type->value : (string) $scope->type;

        if ($type !== FinanceScopeType::Team->value) {
            throw ValidationException::withMessages([
                'team' => __('lang.finance_scope_team_required'),
            ]);
        }
    }

    /**
     * @return array{display_name: string, description: string, permissions: list<string>}
     */
    private function roleDefinition(string $roleKey): array
    {
        return match ($roleKey) {
            'team-owner' => [
                'display_name' => 'Team Owner',
                'description' => 'Owns and administers the team.',
                'permissions' => [
                    'teams.view',
                    'teams.update',
                    'teams.members.manage',
                    'teams.invitations.manage',
                    'teams.settlements.view',
                    'teams.settlements.manage',
                    'teams.settlements.confirm',
                    'teams.contributions.view',
                    'teams.contributions.create',
                    'teams.contributions.record',
                    'teams.contributions.confirm',
                    'teams.contributions.settings.manage',
                    'accounts.view',
                    'accounts.balance.view',
                    'accounts.create',
                    'accounts.update',
                    'accounts.delete',
                    'categories.view',
                    'categories.create',
                    'categories.update',
                    'categories.delete',
                    'transactions.view',
                    'transactions.create',
                    'transactions.update',
                    'transactions.delete',
                    'reports.view',
                    'reports.categories.view',
                    'reports.export',
                ],
            ],
            'team-admin' => [
                'display_name' => 'Team Admin',
                'description' => 'Administers team members and invitations.',
                'permissions' => [
                    'teams.view',
                    'teams.update',
                    'teams.members.manage',
                    'teams.invitations.manage',
                    'teams.settlements.view',
                    'teams.settlements.manage',
                    'teams.settlements.confirm',
                    'teams.contributions.view',
                    'teams.contributions.create',
                    'teams.contributions.record',
                    'teams.contributions.confirm',
                    'accounts.view',
                    'accounts.balance.view',
                    'accounts.create',
                    'accounts.update',
                    'accounts.delete',
                    'categories.view',
                    'categories.create',
                    'categories.update',
                    'categories.delete',
                    'transactions.view',
                    'transactions.create',
                    'transactions.update',
                    'transactions.delete',
                    'reports.view',
                    'reports.categories.view',
                ],
            ],
            'team-treasurer' => [
                'display_name' => 'Team Treasurer',
                'description' => 'Manages team finance and settlement cycles.',
                'permissions' => [
                    'teams.view',
                    'teams.settlements.view',
                    'teams.settlements.manage',
                    'teams.settlements.confirm',
                    'teams.contributions.view',
                    'teams.contributions.record',
                    'teams.contributions.confirm',
                    'teams.contributions.settings.manage',
                    'accounts.view',
                    'accounts.balance.view',
                    'accounts.create',
                    'accounts.update',
                    'accounts.delete',
                    'categories.view',
                    'categories.create',
                    'categories.update',
                    'categories.delete',
                    'transactions.view',
                    'transactions.create',
                    'transactions.update',
                    'transactions.delete',
                    'reports.view',
                    'reports.categories.view',
                ],
            ],
            'team-member' => [
                'display_name' => 'Team Member',
                'description' => 'Participates in the team.',
                'permissions' => [
                    'teams.view',
                    'teams.settlements.view',
                    'teams.contributions.view',
                    'teams.contributions.create',
                    'accounts.view',
                    'categories.view',
                    'transactions.view',
                    'reports.view',
                ],
            ],
            default => throw ValidationException::withMessages([
                'role_key' => __('lang.team_role_invalid'),
            ]),
        };
    }
}
