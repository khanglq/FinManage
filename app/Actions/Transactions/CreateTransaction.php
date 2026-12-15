<?php

namespace App\Actions\Transactions;

use App\Models\Transaction;
use App\Models\FinanceScope;
use App\Models\User;
use App\Modules\Cashbook\Application\RecordTransaction;

class CreateTransaction
{
    public function handle(User $user, FinanceScope $organization, array $data): Transaction
    {
        return app(RecordTransaction::class)->handle($user, $organization, $data);
    }
}
