<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Internal dependency inventory; callers must not expose its IDs without authorization. */
final class ScopeChangeDependencies
{
    /** Caller holds the Personal owner lock for the current locking read. */
    public function personalMembershipScopeIds(FinanceScope $scope, bool $current = false): array
    {
        $query = DB::table('finance_scope_members')->where('user_id', $scope->owner_user_id)->orderBy('finance_scope_id');
        if ($current) $query->lockForUpdate();

        return $query->pluck('finance_scope_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @return list<int> */
    public function ids(FinanceScope $scope, bool $current = false): array
    {
        if ($current && DB::transactionLevel() < 1) throw new \LogicException('Current dependency inspection requires a transaction.');
        $scopeQuery = DB::table('finance_scopes')->where('id', $scope->id);
        if ($current) $scopeQuery->lockForUpdate();
        $currentScope = $scopeQuery->first(['id', 'type', 'parent_scope_id', 'owner_user_id']);
        if (! $currentScope) {
            throw new RuntimeException('Scope no longer exists.');
        }
        $ids = [(int) $currentScope->id];
        if ($currentScope->type === 'project' && $currentScope->parent_scope_id !== null) {
            $ids[] = (int) $currentScope->parent_scope_id;
        } elseif ($currentScope->type === 'organization') {
            $ids = [...$ids, ...DB::table('finance_scopes')->where('type', 'project')
                ->where('parent_scope_id', $currentScope->id)->when($current, fn ($query) => $query->lockForUpdate())
                ->pluck('id')->map(fn ($id): int => (int) $id)->all()];
        }

        $relations = [
            ['team_transaction_splits', 'member_user_id'],
            ['team_member_settlements', 'member_user_id'],
            ['team_contributions', 'contributor_user_id'],
            ['team_settlement_payments', 'member_user_id'],
        ];
        if ($currentScope->type === 'team') {
            $users = collect();
            foreach ($relations as [$table, $userField]) {
                $users = $users->merge(DB::table($table)->where('finance_scope_id', $currentScope->id)
                    ->when($current, fn ($query) => $query->lockForUpdate())->pluck($userField));
            }
            $ids = [...$ids, ...DB::table('finance_scopes')->where('type', 'personal')
                ->whereIn('owner_user_id', $users->filter()->unique()->all())
                ->when($current, fn ($query) => $query->lockForUpdate())->pluck('id')->map(fn ($id): int => (int) $id)->all()];
        } elseif ($currentScope->type === 'personal' && $currentScope->owner_user_id !== null) {
            // A Team can create a split for an existing member at any time.
            $memberships = DB::table('finance_scope_members as membership')
                ->join('finance_scopes as team', 'team.id', '=', 'membership.finance_scope_id')
                ->where('membership.user_id', $currentScope->owner_user_id)->where('team.type', 'team')
                ->when($current, fn ($query) => $query->lockForUpdate())->pluck('team.id')->map(fn ($id): int => (int) $id)->all();
            $ids = [...$ids, ...$memberships];
            foreach ($relations as [$table, $userField]) {
                $ids = [...$ids, ...DB::table($table)->where($userField, $currentScope->owner_user_id)
                    ->when($current, fn ($query) => $query->lockForUpdate())->pluck('finance_scope_id')->map(fn ($id): int => (int) $id)->all()];
            }
        }

        $linked = DB::table('finance_operation_transactions as own_link')
            ->join('transactions as own_transaction', 'own_transaction.id', '=', 'own_link.transaction_id')
            ->join('finance_operation_transactions as other_link', 'other_link.finance_operation_id', '=', 'own_link.finance_operation_id')
            ->join('transactions as other_transaction', 'other_transaction.id', '=', 'other_link.transaction_id')
            ->where('own_transaction.finance_scope_id', $currentScope->id)
            ->whereNotNull('other_transaction.finance_scope_id')->distinct()
            ->when($current, fn ($query) => $query->lockForUpdate())->pluck('other_transaction.finance_scope_id');
        $ids = array_values(array_unique([...$ids, ...$linked->map(fn ($id): int => (int) $id)->all()]));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** @return array<int, array{data_revision: int, settings_version: int, business_timezone: string|null, active_change_id: int|null}> */
    public function snapshot(FinanceScope $scope, bool $current = false): array
    {
        $ids = $this->ids($scope, current: $current);
        $snapshot = [];
        foreach ($ids as $id) {
            $query = DB::table('finance_scopes')->where('id', $id);
            if ($current) $query->lockForUpdate();
            $row = $query->first(['id', 'data_revision', 'settings_version', 'business_timezone', 'active_change_id']);
            if (! $row) throw new RuntimeException('A dependent scope no longer exists.');
            $snapshot[(int) $row->id] = ['data_revision' => (int) $row->data_revision,
                'settings_version' => (int) $row->settings_version, 'business_timezone' => $row->business_timezone,
                'active_change_id' => $row->active_change_id === null ? null : (int) $row->active_change_id];
        }

        return $snapshot;
    }
}
