<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final class ScopeCurrentAccess
{
    /** Caller holds the scope fence; locking reads bypass an older MySQL snapshot. */
    public function assertPersonalOwner(FinanceScope $scope, User $actor): void
    {
        if (DB::transactionLevel() < 1) throw new LogicException('Current access checks require a transaction.');
        $currentScope = DB::table('finance_scopes')->where('id', $scope->id)->lockForUpdate()
            ->first(['type', 'status', 'owner_user_id', 'deleted_at']);
        $currentActor = User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->first();
        if (! $currentScope || $currentScope->type !== 'personal' || $currentScope->status !== 'active'
            || $currentScope->deleted_at !== null || ! $currentActor || (int) $currentScope->owner_user_id !== (int) $currentActor->id) {
            throw new AuthorizationException();
        }
    }

    /** Caller holds all inventoried scope locks before checking current grants. */
    public function assertScopedPreviewAccess(FinanceScope $scope, User $actor): void
    {
        if (DB::transactionLevel() < 1) throw new LogicException('Current access checks require a transaction.');
        $guard = app(ImportAuthorizationSnapshotGuard::class);
        try {
            $grants = $guard->lockAndVerify($actor, (int) $scope->id, 'preview');
            $leaves = collect();
            foreach (['transactions', 'budgets'] as $table) {
                $leaves = $leaves->merge(DB::table($table)->where('finance_scope_id', $scope->id)
                    ->whereNotNull('sub_category_id')->pluck('sub_category_id'));
            }
            $guard->lockMasters([], $leaves->map(fn ($id): int => (int) $id)->all(), $grants);
        } catch (ValidationException) {
            throw new AuthorizationException();
        }
        $current = DB::table('finance_scopes')->where('id', $scope->id)->lockForUpdate()->first(['type', 'status', 'owner_user_id', 'deleted_at']);
        if (! $current || $current->status !== 'active' || $current->deleted_at !== null
            || (int) $current->owner_user_id !== (int) $actor->id) throw new AuthorizationException();
        $permissions = app(ScopedPermissionReadLock::class);
        $management = match ($scope->type) {
            FinanceScopeType::Project => 'projects.update',
            FinanceScopeType::Team => 'teams.update',
            FinanceScopeType::Organization => null,
            default => throw new AuthorizationException(),
        };
        if ($management !== null && ! $permissions->allows($actor, $scope, $management)) throw new AuthorizationException();
        foreach (['transactions' => 'transactions.view', 'accounts' => 'accounts.view',
            'budgets' => 'budgets.view', 'goals' => 'goals.view'] as $table => $permission) {
            if (DB::table($table)->where('finance_scope_id', $scope->id)->exists()
                && ! $permissions->allows($actor, $scope, $permission)) throw new AuthorizationException();
        }
        if ($scope->type !== FinanceScopeType::Organization) return;

        $sources = DB::table('finance_category_mappings as mapping')
            ->leftJoin('sub_categories as source', 'source.id', '=', 'mapping.source_sub_category_id')
            ->where('mapping.target_scope_id', $scope->id)->get(['mapping.source_sub_category_id', 'source.finance_scope_id']);
        foreach ($sources->groupBy('finance_scope_id') as $sourceScopeId => $rows) {
            $source = FinanceScope::query()->find($sourceScopeId);
            if (! $source || $source->type !== FinanceScopeType::Project || (int) $source->parent_scope_id !== (int) $scope->id) {
                throw new AuthorizationException();
            }
        }
    }
}
