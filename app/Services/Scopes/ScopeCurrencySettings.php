<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Finance\CurrencyCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ScopeCurrencySettings
{
    private const MONETARY_TABLES = [
        'accounts', 'transactions', 'budgets', 'goals', 'team_contributions',
        'team_settlement_batches', 'team_member_settlements', 'team_settlement_payments',
        'team_transaction_splits', 'team_transaction_split_revisions',
    ];

    public function __construct(
        private readonly ScopeWriteFence $fence,
        private readonly ScopeCurrentAccess $access,
        private readonly ScopeSettingsVersionGuard $versions,
        private readonly CurrencyCatalog $catalog,
    ) {}

    public function isEmpty(FinanceScope $scope, bool $current = false): bool
    {
        if ($current && DB::transactionLevel() < 1) throw new \LogicException('Current inspection requires a transaction.');
        // Include archived and soft-deleted rows. A zero balance is still an account.
        foreach (self::MONETARY_TABLES as $table) {
            if ($this->hasRows(DB::table($table)->where('finance_scope_id', $scope->id), $current)) {
                return false;
            }
        }

        if ($scope->type === FinanceScopeType::Personal) {
            $member = (int) $scope->owner_user_id;
            if ($this->hasRows(DB::table('team_transaction_splits')->where('member_user_id', $member)
                ->whereIn('status', ['pending', 'included']), $current)
                || $this->hasRows(DB::table('team_member_settlements')->where('member_user_id', $member)
                    ->whereIn('status', ['open', 'pending_confirmation', 'partial', 'overdue']), $current)
                || $this->hasRows(DB::table('team_settlement_payments')->where('member_user_id', $member)
                    ->where('status', 'pending_confirmation'), $current)) {
                return false;
            }
        }

        return true;
    }

    private function hasRows(\Illuminate\Database\Query\Builder $query, bool $current): bool
    {
        return $current ? $query->lockForUpdate()->first(['id']) !== null : $query->exists();
    }

    /** @return list<int> */
    public function relatedTeamIds(FinanceScope $scope, bool $current = false): array
    {
        if ($current && DB::transactionLevel() < 1) throw new \LogicException('Current dependency inspection requires a transaction.');
        if ($scope->type !== FinanceScopeType::Personal) {
            return [];
        }
        $member = (int) $scope->owner_user_id;
        $ids = DB::table('finance_scope_members as member')
            ->join('finance_scopes as team', 'team.id', '=', 'member.finance_scope_id')
            ->where('member.user_id', $member)->where('team.type', 'team')
            ->when($current, fn ($query) => $query->lockForUpdate())->pluck('team.id');
        foreach (['team_transaction_splits', 'team_member_settlements', 'team_settlement_payments'] as $table) {
            $ids = $ids->merge(DB::table($table)->where('member_user_id', $member)
                ->when($current, fn ($query) => $query->lockForUpdate())->pluck('finance_scope_id'));
        }

        return $ids->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
    }

    public function changeEmptyScope(FinanceScope $scope, User $actor, int $version, string $currency): void
    {
        $teamIds = $this->relatedTeamIds($scope);
        $authorize = function () use ($scope, $actor, $teamIds): void {
            if ($scope->type === FinanceScopeType::Personal) {
                $this->access->assertPersonalOwner($scope, $actor);
                if (array_diff($this->relatedTeamIds($scope, current: true), $teamIds) !== []) {
                    throw ValidationException::withMessages(['scope_settings_version' => __('lang.scope_form_stale')]);
                }
            } else {
                $this->access->assertScopedPreviewAccess($scope, $actor);
            }
        };
        $this->fence->run(array_merge([(int) $scope->id], $teamIds), function () use ($scope, $version, $currency): void {
            $current = FinanceScope::query()->lockForUpdate()->findOrFail($scope->id);
            $this->versions->assertCurrent((int) $current->id, $version);
            if ($current->type === FinanceScopeType::Project && ! $current->parent()->where('status', 'active')->sharedLock()->first()) {
                throw new AuthorizationException();
            }
            if (! $this->isEmpty($current, current: true)) {
                throw ValidationException::withMessages(['currency' => __('lang.scope_currency_conversion_required')]);
            }
            $code = $this->catalog->forNewScope($currency);
            if ($code === $current->currency_code) {
                throw ValidationException::withMessages(['currency' => __('lang.scope_currency_unchanged')]);
            }
            $metadata = $current->metadata ?? [];
            if ($current->type === FinanceScopeType::Team && array_key_exists('currency', $metadata)) {
                $metadata['currency'] = $code;
                $current->metadata = $metadata;
            }
            $current->currency_code = $code;
            $current->settings_version = $version + 1;
            $current->increment('data_revision');
            $current->save();
        }, didWrite: static fn (): bool => false, authorizeBeforeConflict: $authorize);
    }
}
