<?php

namespace App\Actions\Accounts;

use App\Models\Account;

class DeleteAccount
{
    public function handle(Account $account): void
    {
        $account->delete();
    }
}
