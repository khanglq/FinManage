<?php

namespace App\Services\Finance;

use App\Enums\FinanceOperationTransactionRole;
use App\Models\FinanceOperation;
use App\Models\FinanceOperationTransaction;
use App\Models\Transaction;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final class OperationLegGuard
{
    public function attach(FinanceOperation $operation, Transaction $transaction, FinanceOperationTransactionRole $role,
        int $scopeId, int $actorId, string $amount, string $currency, string $status): FinanceOperationTransaction
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('An operation leg must be attached in a transaction.');
        }
        if (DB::getDriverName() === 'sqlite') {
            DB::table('transactions')->where('id', $transaction->id)->whereNull('deleted_at')->update(['id' => DB::raw('id')]);
        }
        $current = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);
        $expectedType = $role === FinanceOperationTransactionRole::PersonalOutflow ? 'expense' : 'income';
        if ((int) $operation->initiated_by_user_id !== $actorId || (int) $current->created_by_user_id !== $actorId
            || (int) $current->finance_scope_id !== $scopeId || $current->type !== $expectedType || $current->status !== $status
            || app(TransactionCurrencyReader::class)->historical($current) !== strtoupper($currency)
            || ! BigDecimal::of($current->amount)->isEqualTo($amount) || $current->financeOperationLink()->exists()) {
            throw ValidationException::withMessages(['transaction' => __('lang.finance_operation_transaction_immutable')]);
        }

        return FinanceOperationTransaction::create(['finance_operation_id' => $operation->id, 'transaction_id' => $current->id, 'role' => $role]);
    }

    public function assertOrdinaryTransaction(Transaction $transaction): void
    {
        if ($transaction->financeOperationLink()->exists()) {
            throw ValidationException::withMessages([
                'transaction' => __('lang.finance_operation_transaction_immutable'),
            ]);
        }
    }
}
