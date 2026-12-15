<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Database\Seeder;

class AccountSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $financeScopeId = app(DefaultOrganizationScopeService::class)->id();

        foreach ([
            [
                'name' => 'Cash Wallet',
                'account_number' => 'CASH-001',
                'opening_balance' => '5000000.000',
                'description' => 'Demo cash account for daily spending.',
                'type' => 'cash',
                'currency' => 'VND',
            ],
            [
                'name' => 'Bank Account',
                'account_number' => 'BANK-001',
                'opening_balance' => '25000000.000',
                'description' => 'Demo bank account for income and planned payments.',
                'type' => 'bank',
                'currency' => 'VND',
            ],
        ] as $account) {
            Account::updateOrCreate(
                ['finance_scope_id' => $financeScopeId, 'account_number' => $account['account_number']],
                $account + [
                    'created_by_user_id' => $admin->id,
                    'finance_scope_id' => $financeScopeId,
                    'is_active' => true,
                ],
            );
        }
    }
}
