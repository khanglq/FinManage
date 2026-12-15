<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

class TransactionSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $financeScopeId = app(DefaultOrganizationScopeService::class)->id();
        $cash = Account::where('finance_scope_id', $financeScopeId)->where('account_number', 'CASH-001')->firstOrFail();
        $bank = Account::where('finance_scope_id', $financeScopeId)->where('account_number', 'BANK-001')->firstOrFail();
        $base = CarbonImmutable::now()->startOfMonth()->subDays(18);

        $subCategories = SubCategory::where('finance_scope_id', $financeScopeId)->with('category')->get()->keyBy('name');
        $incomeNames = ['Monthly Salary', 'Client Project', 'Consulting', 'Bonus'];
        $expenseNames = ['Lunch', 'Coffee', 'Groceries', 'Fuel', 'Ride Hailing', 'Course', 'Books', 'Electricity', 'Internet'];

        for ($i = 0; $i < 44; $i++) {
            $isIncome = $i % 7 === 0;
            $subCategoryName = $isIncome
                ? $incomeNames[$i % count($incomeNames)]
                : $expenseNames[$i % count($expenseNames)];
            $amount = $isIncome
                ? 7000000 + ($i * 125000)
                : 45000 + (($i % 9) * 135000);

            Transaction::updateOrCreate(
                [
                    'finance_scope_id' => $financeScopeId,
                    'reference' => 'SEED-SETTLED-'.$i,
                ],
                [
                    'created_by_user_id' => $admin->id,
                    'finance_scope_id' => $financeScopeId,
                    'account_id' => $isIncome ? $bank->id : $cash->id,
                    'sub_category_id' => $subCategories[$subCategoryName]->id,
                    'type' => $isIncome ? 'income' : 'expense',
                    'status' => 'settled',
                    'name' => ($isIncome ? 'Income ' : 'Expense ').($i + 1),
                    'amount' => number_format($amount, 3, '.', ''),
                    'transaction_date' => $base->addDays($i)->toDateString(),
                    'due_date' => null,
                    'description' => 'Deterministic demo transaction.',
                ],
            );
        }

        foreach ([
            ['type' => 'upcoming_income', 'name' => 'Expected freelance payment', 'sub' => 'Client Project', 'amount' => '8500000.000', 'account' => $bank],
            ['type' => 'upcoming_income', 'name' => 'Expected bonus', 'sub' => 'Bonus', 'amount' => '2500000.000', 'account' => $bank],
            ['type' => 'upcoming_expense', 'name' => 'Upcoming electricity bill', 'sub' => 'Electricity', 'amount' => '650000.000', 'account' => $bank],
            ['type' => 'upcoming_expense', 'name' => 'Upcoming course fee', 'sub' => 'Course', 'amount' => '1800000.000', 'account' => $bank],
        ] as $index => $item) {
            Transaction::updateOrCreate(
                [
                    'finance_scope_id' => $financeScopeId,
                    'reference' => 'SEED-UPCOMING-'.$index,
                ],
                [
                    'created_by_user_id' => $admin->id,
                    'finance_scope_id' => $financeScopeId,
                    'account_id' => $item['account']->id,
                    'sub_category_id' => $subCategories[$item['sub']]->id,
                    'type' => $item['type'],
                    'status' => 'upcoming',
                    'name' => $item['name'],
                    'amount' => $item['amount'],
                    'transaction_date' => CarbonImmutable::now()->addDays($index + 2)->toDateString(),
                    'due_date' => CarbonImmutable::now()->addDays($index + 2)->toDateString(),
                    'description' => 'Upcoming demo transaction.',
                ],
            );
        }
    }
}
