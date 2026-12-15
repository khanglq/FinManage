<?php

namespace App\Services\Finance;

use App\Enums\TransactionType;
use App\Models\Transaction;
use Illuminate\Validation\ValidationException;

final class TransactionStateGuard
{
    public function assertOrdinaryVoid(Transaction $transaction): void
    {
        $type = TransactionType::tryFrom($transaction->type);
        if (! $type) {
            throw ValidationException::withMessages(['transaction' => __('lang.transaction_state_requires_action')]);
        }

        $this->assertOrdinaryEdit($transaction, $type);
    }

    public function assertOrdinaryEdit(Transaction $transaction, TransactionType $newType): void
    {
        $oldType = TransactionType::tryFrom($transaction->type);
        $allowed = $oldType && ($oldType->isUpcoming()
            ? in_array($transaction->status, ['upcoming', 'pending'], true) && $newType->isUpcoming()
            : in_array($transaction->status, ['settled', 'paid'], true) && ! $newType->isUpcoming());
        if (! $allowed) {
            throw ValidationException::withMessages(['transaction' => __('lang.transaction_state_requires_action')]);
        }
    }
}
