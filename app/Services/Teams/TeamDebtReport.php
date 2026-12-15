<?php

namespace App\Services\Teams;

use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationTransactionRole;
use App\Enums\FinanceOperationType;
use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Models\FinanceScope;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementPayment;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TeamDebtReport
{
    /** @return array{summary: ?array, unavailable: bool} */
    public function forUser(FinanceScope $team, User $user): array
    {
        return DB::transaction(fn (): array => $this->calculateForUser($team, $user));
    }

    private function calculateForUser(FinanceScope $team, User $user): array
    {
        if (! $user->can('teams.settlements.view')) {
            return ['summary' => null, 'unavailable' => false];
        }

        $visible = app(CategoryScopeService::class)->includingArchived()
            ->applyToTransactions(Transaction::query(), $user, FinanceContext::team($team))->select('id');
        $query = TeamMemberSettlement::query()->where('finance_scope_id', $team->id)
            ->with(['batch', 'splits.transaction', 'payments.teamTransaction', 'payments.operation.transactionLinks',
                'payments.personalTransaction.financeScope' => fn ($scope) => $scope->withTrashed()]);

        if (! $user->can('teams.settlements.manage') && ! $user->can('teams.settlements.confirm')) {
            $query->where('member_user_id', $user->id);
        } else {
            $query->where(fn ($q) => $q->where('member_user_id', $user->id)
                ->orWhere(fn ($other) => $other->whereHas('splits')
                    ->whereDoesntHave('splits', fn ($splits) => $splits->whereNotIn('transaction_id', clone $visible))));
        }

        $settlements = $query->get();
        if ($settlements->isEmpty()) {
            return ['summary' => null, 'unavailable' => false];
        }

        try {
            $currency = app(TeamCurrencyGuard::class)->inspect($team);
        } catch (ValidationException) {
            return ['summary' => null, 'unavailable' => true];
        }
        if (! $currency) {
            return ['summary' => null, 'unavailable' => true];
        }

        $adjustments = DB::table('settlement_adjustments')->whereIn('team_member_settlement_id', $settlements->pluck('id'))
            ->get(['team_member_settlement_id', 'amount'])->groupBy('team_member_settlement_id');
        $due = BigDecimal::zero();
        $paid = BigDecimal::zero();

        foreach ($settlements as $settlement) {
            if ((int) $settlement->batch?->finance_scope_id !== (int) $team->id
                || strtoupper(trim((string) $settlement->batch?->currency)) !== $currency
                || $settlement->splits->isEmpty()) {
                return ['summary' => null, 'unavailable' => true];
            }

            $splitTotal = BigDecimal::zero();
            foreach ($settlement->splits as $split) {
                if ((int) $split->finance_scope_id !== (int) $team->id
                    || (int) $split->member_user_id !== (int) $settlement->member_user_id
                    || $split->status !== TeamTransactionSplit::STATUS_INCLUDED
                    || ! $split->transaction || (int) $split->transaction->finance_scope_id !== (int) $team->id
                    || strtoupper(trim((string) $split->transaction->currency_snapshot)) !== $currency) {
                    return ['summary' => null, 'unavailable' => true];
                }
                $splitTotal = $splitTotal->plus($split->amount);
            }
            if ($splitTotal->compareTo($settlement->amount_due) !== 0) {
                return ['summary' => null, 'unavailable' => true];
            }

            $confirmed = BigDecimal::zero();
            foreach ($settlement->payments->where('status', TeamSettlementPayment::STATUS_CONFIRMED) as $payment) {
                $operation = $payment->operation;
                $teamTransaction = $payment->teamTransaction;
                $personalTransaction = $payment->personalTransaction;
                $personalScope = $personalTransaction?->financeScope;
                if ((int) $payment->finance_scope_id !== (int) $team->id
                    || (int) $payment->member_user_id !== (int) $settlement->member_user_id
                    || ! $operation || $operation->type !== FinanceOperationType::TeamSettlementPayment
                    || $operation->status !== FinanceOperationStatus::Confirmed || $operation->transactionLinks->count() !== 2
                    || (int) $operation->transactionLinks->firstWhere('role', FinanceOperationTransactionRole::TeamInflow)?->transaction_id !== (int) $payment->team_payment_transaction_id
                    || (int) $operation->transactionLinks->firstWhere('role', FinanceOperationTransactionRole::PersonalOutflow)?->transaction_id !== (int) $payment->personal_transaction_id
                    || ! $teamTransaction || (int) $teamTransaction->finance_scope_id !== (int) $team->id
                    || $teamTransaction->type !== 'income' || $teamTransaction->status !== 'settled'
                    || ! $personalScope || $personalScope->type !== FinanceScopeType::Personal
                    || (int) $personalScope->owner_user_id !== (int) $payment->member_user_id
                    || $personalTransaction->type !== 'expense' || $personalTransaction->status !== 'settled') {
                    return ['summary' => null, 'unavailable' => true];
                }
                foreach ([$teamTransaction, $personalTransaction] as $transaction) {
                    if (! $transaction || strtoupper(trim((string) $transaction->currency_snapshot)) !== $currency
                        || BigDecimal::of($transaction->amount)->compareTo($payment->amount) !== 0) {
                        return ['summary' => null, 'unavailable' => true];
                    }
                }
                $confirmed = $confirmed->plus($payment->amount);
            }
            $effectiveDue = BigDecimal::of($settlement->amount_due);
            foreach ($adjustments->get($settlement->id, collect()) as $adjustment) {
                $effectiveDue = $effectiveDue->plus($adjustment->amount);
            }
            if ($confirmed->compareTo($settlement->amount_paid) !== 0 || $effectiveDue->compareTo($confirmed) < 0) {
                return ['summary' => null, 'unavailable' => true];
            }
            $due = $due->plus($effectiveDue);
            $paid = $paid->plus($confirmed);
        }

        return ['summary' => ['currency' => $currency, 'due' => (string) $due->toScale(3),
            'paid' => (string) $paid->toScale(3), 'remaining' => (string) $due->minus($paid)->toScale(3)], 'unavailable' => false];
    }
}
