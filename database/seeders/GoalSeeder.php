<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Goal;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

class GoalSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $financeScopeId = app(DefaultOrganizationScopeService::class)->id();
        $bank = Account::where('finance_scope_id', $financeScopeId)->where('account_number', 'BANK-001')->firstOrFail();

        foreach ([
            [
                'name' => 'Emergency Fund',
                'opening_amount' => '18000000.000',
                'target_amount' => '50000000.000',
                'deposit_amount' => '0.000',
                'description' => 'Baseline emergency fund goal.',
            ],
            [
                'name' => 'Laptop Upgrade',
                'opening_amount' => '10000000.000',
                'target_amount' => '30000000.000',
                'deposit_amount' => '0.000',
                'description' => 'Work equipment saving goal.',
            ],
        ] as $goal) {
            Goal::updateOrCreate(
                ['finance_scope_id' => $financeScopeId, 'name' => $goal['name']],
                [
                    ...$goal,
                    'created_by_user_id' => $admin->id,
                    'finance_scope_id' => $financeScopeId,
                    'account_id' => $bank->id,
                    'target_date' => CarbonImmutable::now()->addMonths(8)->toDateString(),
                    'status' => 'active',
                ],
            );
        }
    }
}
