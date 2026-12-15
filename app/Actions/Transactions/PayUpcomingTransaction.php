<?php

namespace App\Actions\Transactions;

use App\Models\Transaction;
use App\Models\FinanceScope;
use App\Models\User;
use App\Modules\Cashbook\Application\RecordTransaction;

class PayUpcomingTransaction
{
    public function handle(User $user, FinanceScope $organization, Transaction $transaction, ?int $accountId = null): Transaction
    {
        return app(RecordTransaction::class)->pay($user, $organization, $transaction, $accountId);
    }
}
