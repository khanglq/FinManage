<?php

namespace App\Services\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Contracts\Scopes\ScopeCapabilityResolver;
use App\Enums\ScopeCapability;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TeamTransactionSplitService
{
    public function __construct(
        private readonly PermissionProvider $permissions,
        private readonly ScopeCapabilityResolver $capabilities,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return Collection<int, TeamTransactionSplit>
     */
    public function replaceSplits(Transaction $transaction, array $input, User $actor): Collection
    {
        $team = $this->teamForTransaction($transaction);

        return app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($transaction, $team, $input, $actor): Collection {
            $team = app(TeamCurrencyGuard::class)->lockTeam((int) $team->id);
            $this->authorizeManagement($team, $actor);
            $lockedTransaction = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $currency = strtoupper(app(TransactionCurrencyReader::class)->resolve($lockedTransaction) ?: (string) config('finmanage.currency', 'VND'));
            app(TeamCurrencyGuard::class)->assertWritable($team, $currency, 'transaction');
            $existing = TeamTransactionSplit::query()
                ->where('transaction_id', $lockedTransaction->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($existing->contains('status', TeamTransactionSplit::STATUS_INCLUDED)) {
                throw ValidationException::withMessages([
                    'splits' => __('lang.split_already_settled'),
                ]);
            }

            $before = $existing->where('status', '!=', TeamTransactionSplit::STATUS_SUPERSEDED);
            $protected = $existing->isNotEmpty() && \Illuminate\Support\Facades\Schema::hasTable('team_split_currency_bases')
                ? DB::table('team_split_currency_bases')->whereIn('split_id', $existing->modelKeys())
                    ->orderBy('id')->lockForUpdate()->pluck('split_id')->flip()
                : collect();

            if (! filter_var($input['enabled'] ?? false, FILTER_VALIDATE_BOOL)) {
                if ($before->isNotEmpty()) {
                    $this->retireRemoved($before, [], $protected);
                    $this->recordRevision($lockedTransaction, $actor, 'disable', $before, new Collection);
                }

                return new Collection;
            }

            $mode = (string) ($input['mode'] ?? '');

            if (! in_array($mode, ['equal', 'custom'], true)) {
                throw ValidationException::withMessages([
                    'mode' => __('lang.split_mode_invalid'),
                ]);
            }

            $participantIds = filter_var($input['select_all'] ?? false, FILTER_VALIDATE_BOOL)
                ? $this->activeMemberIds($team)
                : array_map('intval', (array) ($input['participant_ids'] ?? []));

            if ($participantIds === []) {
                throw ValidationException::withMessages([
                    'participant_ids' => __('lang.split_member_required'),
                ]);
            }

            if (count($participantIds) !== count(array_unique($participantIds))) {
                throw ValidationException::withMessages([
                    'participant_ids' => __('lang.split_duplicate_member'),
                ]);
            }

            $this->assertActiveParticipants($team, $participantIds);

            app(MoneyAmountPrecision::class)->assertAllowed((string) $lockedTransaction->amount, $currency, 'transaction.amount');
            $transactionAmount = $this->minorUnits($lockedTransaction->amount, 'transaction.amount');
            $unitFactor = match ($currency) {
                'VND' => 1000,
                'USD' => 10,
            };
            $amounts = $mode === 'equal'
                ? $this->equalAmounts($transactionAmount, $participantIds, (int) $lockedTransaction->created_by_user_id, $unitFactor)
                : $this->customAmounts($participantIds, (array) ($input['amounts'] ?? []), $transactionAmount, $currency);

            $this->retireRemoved($before, $participantIds, $protected);
            $byMember = $existing->keyBy('member_user_id');

            foreach ($participantIds as $index => $memberUserId) {
                $amount = $this->formatMinorUnits($amounts[$index]);
                $prior = $byMember->get($memberUserId);
                if ($prior && $protected->has($prior->id)) {
                    // The unique transaction/member pair owns a stable ID. A replacement
                    // starts an independent obligation, never a continuation of its FX chain.
                    if ($prior->status !== TeamTransactionSplit::STATUS_PENDING || $prior->amount !== $amount) {
                        TeamTransactionSplit::query()->whereKey($prior->id)->update([
                            'amount' => $amount, 'status' => TeamTransactionSplit::STATUS_PENDING,
                            'currency_generation' => $prior->currency_generation + 1,
                            'created_by_user_id' => $actor->id, 'note' => null,
                        ]);
                    }
                    continue;
                }
                TeamTransactionSplit::query()->create([
                    'transaction_id' => $lockedTransaction->id,
                    'finance_scope_id' => $team->id,
                    'member_user_id' => $memberUserId,
                    'amount' => $amount,
                    'status' => TeamTransactionSplit::STATUS_PENDING,
                    'created_by_user_id' => $actor->id,
                ]);
            }

            $replacement = $lockedTransaction->teamSplits()->get();
            $this->recordRevision($lockedTransaction, $actor, 'replace', $before, $replacement);

            return $replacement;
        });
    }

    private function retireRemoved(Collection $before, array $participants, \Illuminate\Support\Collection $protected): void
    {
        // Preserve normal replacement semantics for rows without conversion history.
        $replaceable = $before->reject(fn ($row) => $protected->has($row->id));
        if ($replaceable->isNotEmpty()) {
            TeamTransactionSplit::query()->whereKey($replaceable->modelKeys())->delete();
        }
        $retired = $before->filter(fn ($row) => $protected->has($row->id)
            && ! in_array((int) $row->member_user_id, $participants, true));
        if ($retired->isNotEmpty()) {
            TeamTransactionSplit::query()->whereKey($retired->modelKeys())
                ->update(['status' => TeamTransactionSplit::STATUS_SUPERSEDED]);
        }
    }

    public function waive(TeamTransactionSplit $split, User $actor, ?string $note = null): TeamTransactionSplit
    {
        $team = $this->teamForTransaction($split->transaction()->firstOrFail());

        return app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($team, $split, $actor, $note): TeamTransactionSplit {
            $team = app(TeamCurrencyGuard::class)->lockTeam((int) $team->id);
            $this->authorizeManagement($team, $actor);
            $transaction = Transaction::query()->lockForUpdate()->findOrFail($split->transaction_id);
            $currency = app(TransactionCurrencyReader::class)->resolve($transaction);
            app(TeamCurrencyGuard::class)->assertWritable($team, $currency, 'transaction');
            $before = $transaction->teamSplits()->lockForUpdate()->get();
            $current = $before->firstWhere('id', $split->id);
            if (! $current || $current->status !== TeamTransactionSplit::STATUS_PENDING) {
                throw ValidationException::withMessages(['split' => __('lang.split_waive_pending_only')]);
            }
            $before = $before->map(fn (TeamTransactionSplit $item): TeamTransactionSplit => clone $item);
            $current->update(['status' => TeamTransactionSplit::STATUS_WAIVED, 'note' => $note]);
            $after = $transaction->teamSplits()->get();
            $this->recordRevision($transaction, $actor, 'waive', $before, $after);
            return $current->refresh();
        });
    }

    private function recordRevision(Transaction $transaction, User $actor, string $action, Collection $before, Collection $after): void
    {
        $before->loadMissing('member:id,name');
        $after->loadMissing('member:id,name');
        $snapshot = static fn (Collection $items): array => $items->map(static fn (TeamTransactionSplit $item): array => [
            'id' => $item->id,
            'member_user_id' => $item->member_user_id,
            'member_name' => $item->member?->name,
            'currency_generation' => $item->currency_generation ?? 1,
            'amount' => $item->amount,
            'status' => $item->status,
            'note' => $item->note,
            'team_member_settlement_id' => $item->team_member_settlement_id,
        ])->values()->all();

        DB::table('team_transaction_split_revisions')->insert([
            'transaction_id' => $transaction->id,
            'finance_scope_id' => $transaction->finance_scope_id,
            'actor_user_id' => $actor->id,
            'version' => ((int) DB::table('team_transaction_split_revisions')->where('transaction_id', $transaction->id)->max('version')) + 1,
            'action' => $action,
            'before_state' => json_encode($snapshot($before), JSON_THROW_ON_ERROR),
            'after_state' => json_encode($snapshot($after), JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public function voidPendingSplits(Transaction $transaction, User $actor): void
    {
        app(ScopeWriteFence::class)->run([(int) $transaction->finance_scope_id], function () use ($transaction, $actor): void {
            $before = $transaction->teamSplits()->lockForUpdate()->orderBy('id')->get();
            if ($before->contains('status', TeamTransactionSplit::STATUS_INCLUDED)) {
                throw ValidationException::withMessages(['transaction' => __('lang.team_void_included_split')]);
            }
            if (! $before->contains('status', TeamTransactionSplit::STATUS_PENDING)) {
                return;
            }
            $transaction->teamSplits()->where('status', TeamTransactionSplit::STATUS_PENDING)
                ->update(['status' => TeamTransactionSplit::STATUS_VOIDED]);
            $after = $transaction->teamSplits()->orderBy('id')->get();
            $this->recordRevision($transaction, $actor, 'void', $before, $after);
        });
    }

    private function teamForTransaction(Transaction $transaction): FinanceScope
    {
        $scope = $transaction->financeScope()->first();

        if (! $scope) {
            throw ValidationException::withMessages([
                'transaction' => __('lang.split_team_transaction_required'),
            ]);
        }

        $this->capabilities->assertSupports($scope, ScopeCapability::TeamSettlement);

        return $scope;
    }

    private function authorizeManagement(FinanceScope $team, User $actor): void
    {
        $isActiveMember = FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('user_id', $actor->id)
            ->where('status', 'active')
            ->exists();

        $canManage = (int) $team->owner_user_id === (int) $actor->id
            || $this->permissions->canInScope($actor, $team, 'transactions.update');

        if (! $isActiveMember || ! $canManage) {
            throw ValidationException::withMessages([
                'actor' => __('lang.split_manage_forbidden'),
            ]);
        }
    }

    /**
     * @return list<int>
     */
    private function activeMemberIds(FinanceScope $team): array
    {
        return FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('status', 'active')
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();
    }

    /**
     * @param  list<int>  $participantIds
     */
    private function assertActiveParticipants(FinanceScope $team, array $participantIds): void
    {
        $activeCount = FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('status', 'active')
            ->whereIn('user_id', $participantIds)
            ->distinct()
            ->count('user_id');

        if ($activeCount !== count($participantIds)) {
            throw ValidationException::withMessages([
                'participant_ids' => __('lang.split_participants_active'),
            ]);
        }
    }

    /**
     * @param  list<int>  $participantIds
     * @return list<int>
     */
    private function equalAmounts(int $total, array $participantIds, int $creatorId, int $unitFactor): array
    {
        $participantCount = count($participantIds);
        $units = intdiv($total, $unitFactor);
        if ($units < $participantCount) {
            throw ValidationException::withMessages(['amounts' => __('lang.money_split_amount_too_small')]);
        }
        $base = intdiv($units, $participantCount);
        $remainder = $units % $participantCount;
        $amounts = array_fill(0, $participantCount, $base);
        $order = array_keys($participantIds);
        $creatorIndex = array_search($creatorId, $participantIds, true);
        if ($creatorIndex !== false) {
            $order = array_values(array_filter($order, fn (int $index): bool => $index !== $creatorIndex));
            array_unshift($order, $creatorIndex);
        }
        for ($index = 0; $index < $remainder; $index++) {
            $amounts[$order[$index]]++;
        }

        return array_map(fn (int $amount): int => $amount * $unitFactor, $amounts);
    }

    /**
     * @param  list<int>  $participantIds
     * @param  array<int|string, mixed>  $inputAmounts
     * @return list<int>
     */
    private function customAmounts(array $participantIds, array $inputAmounts, int $expectedTotal, string $currency): array
    {
        $amounts = [];

        foreach ($participantIds as $participantId) {
            if (! array_key_exists($participantId, $inputAmounts)
                && ! array_key_exists((string) $participantId, $inputAmounts)) {
                throw ValidationException::withMessages([
                    "amounts.{$participantId}" => __('lang.split_amounts_required'),
                ]);
            }

            $value = $inputAmounts[$participantId] ?? $inputAmounts[(string) $participantId];
            $amount = $this->minorUnits($value, "amounts.{$participantId}");
            app(MoneyAmountPrecision::class)->assertAllowed((string) $value, $currency, "amounts.{$participantId}");

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    "amounts.{$participantId}" => __('lang.split_amount_positive'),
                ]);
            }

            $amounts[] = $amount;
        }

        if (array_sum($amounts) !== $expectedTotal) {
            throw ValidationException::withMessages([
                'amounts' => __('lang.split_total_mismatch'),
            ]);
        }

        return $amounts;
    }

    private function minorUnits(mixed $value, string $field): int
    {
        $normalized = trim((string) $value);

        if (! preg_match('/^\d+(?:\.\d{1,3})?$/', $normalized)) {
            throw ValidationException::withMessages([
                $field => __('lang.amount_invalid_message'),
            ]);
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');
        $minorUnits = ((int) $whole * 1000) + (int) str_pad($fraction, 3, '0');

        if ($minorUnits <= 0) {
            throw ValidationException::withMessages([
                $field => __('lang.amount_positive_message'),
            ]);
        }

        return $minorUnits;
    }

    private function formatMinorUnits(int $amount): string
    {
        return intdiv($amount, 1000).'.'.str_pad((string) ($amount % 1000), 3, '0', STR_PAD_LEFT);
    }
}
