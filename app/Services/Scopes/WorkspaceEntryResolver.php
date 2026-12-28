<?php

namespace App\Services\Scopes;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\User;

/** Select an existing, authorized page for each workspace, without granting access. */
final class WorkspaceEntryResolver
{
    /** @var array<int, array<int, true>> */
    private array $activeMemberScopes = [];

    /** @var array<int, array<int, true>> */
    private array $assignedScopes = [];

    public function __construct(private readonly PermissionProvider $permissions) {}

    public function prime(User $user): void
    {
        $id = (int) $user->id;
        $this->activeMemberScopes[$id] = array_fill_keys(FinanceScopeMember::query()
            ->where('user_id', $id)->where('status', 'active')->pluck('finance_scope_id')->map(fn ($scopeId): int => (int) $scopeId)->all(), true);
        $this->assignedScopes[$id] = array_fill_keys($this->permissions->scopeIdsForUser($user), true);
    }

    public function organization(User $user, FinanceScope $scope): ?string
    {
        if (! $this->activeMember($user, $scope)) {
            return null;
        }

        $base = '/organizations/'.rawurlencode((string) $scope->code);
        $ownerSettings = config('finmanage.organization_lifecycle_enabled', false)
            && $user->status === 'active' && (int) $scope->owner_user_id === (int) $user->id;
        if ($ownerSettings && $scope->status === 'archived') {
            return $base.'/settings';
        }
        if ($this->permissions->canInScope($user, $scope, 'projects.view')) {
            return $base;
        }
        if ($this->permissions->canInScope($user, $scope, 'reports.rollup.view')) {
            return $base.'/roll-up-report';
        }
        if ($this->permissions->canInScope($user, $scope, 'transactions.view')) {
            return $base.'/transactions';
        }

        if ($this->permissions->canInScope($user, $scope, 'accounts.view')) {
            return $base.'/accounts';
        }
        if ($this->permissions->canInScope($user, $scope, 'categories.view')) {
            return $base.'/categories';
        }
        if ($this->permissions->canInScope($user, $scope, 'budgets.view')) {
            return $base.'/budgets';
        }
        if ($this->permissions->canInScope($user, $scope, 'goals.view')) {
            return $base.'/goals';
        }
        if ($this->permissions->canInScope($user, $scope, 'reports.accounts.view')) {
            return $base.'/reports/accounts';
        }
        if ($this->permissions->canInScope($user, $scope, 'reports.transactions.view')) {
            return $base.'/reports/transactions';
        }
        if ($this->permissions->canInScope($user, $scope, 'reports.categories.view')) {
            return $base.'/reports/categories';
        }
        if ($this->permissions->canInScope($user, $scope, 'reports.monthly.view')) {
            return $base.'/reports/monthly';
        }
        if ($this->permissions->canInScope($user, $scope, 'reports.income-vs-expense.view')) {
            return $base.'/reports/income-vs-expense';
        }
        if ($this->permissions->canInScope($user, $scope, 'calendar.view')) {
            return $base.'/calendar';
        }
        if ($this->permissions->canInScope($user, $scope, 'reports.view')) {
            return $base.'/reports';
        }
        if ($scope->status === 'active' && ($this->permissions->canInScope($user, $scope, 'organizations.members.manage') || $this->permissions->canInScope($user, $scope, 'organizations.invitations.manage'))) {
            return $base.'/members';
        }
        if ($scope->status === 'active' && $this->permissions->canInScope($user, $scope, 'organizations.roles.manage')) {
            return $base.'/roles';
        }

        return $ownerSettings && $scope->status === 'active' ? $base.'/settings' : null;
    }

    public function project(User $user, Project $project): ?string
    {
        $scope = $project->financeScope;
        if (! $scope || ! $this->activeMember($user, $scope) || ! $this->hasRoleAssignment($user, $scope)) {
            return null;
        }

        return $this->firstAllowed($user, $scope, '/projects/'.rawurlencode((string) $project->code), [
            'dashboard.view' => '', 'transactions.view' => '/transactions', 'accounts.view' => '/accounts',
            'categories.view' => '/categories', 'budgets.view' => '/budgets', 'goals.view' => '/goals',
            'reports.categories.view' => '/reports', 'projects.members.manage' => '/members',
            'projects.roles.manage' => '/roles', 'projects.update' => '/settings',
        ]);
    }

    public function team(User $user, FinanceScope $scope): ?string
    {
        if (! $this->activeMember($user, $scope)) {
            return null;
        }

        $base = '/teams/'.rawurlencode((string) $scope->code);
        $ownerSettings = config('finmanage.team_lifecycle_enabled', false) && $user->status === 'active'
            && (int) $scope->owner_user_id === (int) $user->id;
        if ($ownerSettings && $scope->status === 'archived') return $base.'/settings';

        return $this->firstAllowed($user, $scope, $base, [
            'teams.view' => '', 'transactions.view' => '/transactions', 'accounts.view' => '/accounts',
            'categories.view' => '/categories', 'teams.contributions.view' => '/contributions',
            'teams.settlements.view' => '/settlements', 'teams.members.manage' => '/members',
            'reports.view' => '/reports',
        ]) ?? ($ownerSettings ? $base.'/settings' : null);
    }

    private function activeMember(User $user, FinanceScope $scope): bool
    {
        $id = (int) $user->id;
        if (isset($this->activeMemberScopes[$id])) {
            return isset($this->activeMemberScopes[$id][(int) $scope->id]);
        }

        return FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
            ->where('user_id', $user->id)->where('status', 'active')->exists();
    }

    private function hasRoleAssignment(User $user, FinanceScope $scope): bool
    {
        $id = (int) $user->id;
        if (isset($this->assignedScopes[$id])) {
            return isset($this->assignedScopes[$id][(int) $scope->id]);
        }

        return $this->permissions->hasRoleAssignment($user, $scope);
    }

    /** @param array<string, string> $paths */
    private function firstAllowed(User $user, FinanceScope $scope, string $base, array $paths): ?string
    {
        foreach ($paths as $permission => $path) {
            if ($this->permissions->canInScope($user, $scope, $permission)) {
                return $base.$path;
            }
        }

        return null;
    }
}
