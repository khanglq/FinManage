<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Goal;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Categories\CategoryTreeService;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PersonalDemoSeeder extends Seeder
{
    public function run(): void
    {
        $users = User::whereIn('email', ['admin@example.test', 'user@example.test'])->get();

        foreach ($users as $user) {
            DB::transaction(function () use ($user): void {
                $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);

                // Preserve personal data on repeat runs and existing installations.
                if (Account::withTrashed()->where('finance_scope_id', $scope->id)->exists()
                    || Category::withTrashed()->where('finance_scope_id', $scope->id)->exists()
                    || Transaction::withTrashed()->where('finance_scope_id', $scope->id)->exists()
                    || Budget::withTrashed()->where('finance_scope_id', $scope->id)->exists()
                    || Goal::withTrashed()->where('finance_scope_id', $scope->id)->exists()) {
                    return;
                }

                $cash = Account::create([
                    'created_by_user_id' => $user->id,
                    'finance_scope_id' => $scope->id,
                    'name' => 'Ví tiền mặt mẫu',
                    'account_number' => 'DEMO-PERSONAL-CASH-'.$user->id,
                    'opening_balance' => '500000.000',
                    'type' => 'cash',
                    'currency' => 'VND',
                    'is_active' => true,
                ]);
                $bank = Account::create([
                    'created_by_user_id' => $user->id,
                    'finance_scope_id' => $scope->id,
                    'name' => 'Tài khoản ngân hàng mẫu',
                    'account_number' => 'DEMO-PERSONAL-BANK-'.$user->id,
                    'opening_balance' => '5000000.000',
                    'type' => 'bank',
                    'currency' => 'VND',
                    'is_active' => true,
                ]);

                $income = Category::create([
                    'finance_scope_id' => $scope->id,
                    'name' => 'Thu nhập mẫu',
                    'type' => 'income',
                    'is_active' => true,
                ]);
                $expense = Category::create([
                    'finance_scope_id' => $scope->id,
                    'name' => 'Chi tiêu mẫu',
                    'type' => 'expense',
                    'is_active' => true,
                ]);
                $salary = SubCategory::create([
                    'finance_scope_id' => $scope->id,
                    'category_id' => $income->id,
                    'name' => 'Lương mẫu',
                    'is_active' => true,
                ]);
                $food = SubCategory::create([
                    'finance_scope_id' => $scope->id,
                    'category_id' => $expense->id,
                    'name' => 'Ăn uống mẫu',
                    'is_active' => true,
                ]);
                app(CategoryTreeService::class)->finalizePath($salary);
                app(CategoryTreeService::class)->finalizePath($food);

                foreach ([
                    ['account' => $bank, 'category' => $salary, 'type' => 'income', 'name' => 'Thu nhập mẫu', 'amount' => '10000000.000'],
                    ['account' => $cash, 'category' => $food, 'type' => 'expense', 'name' => 'Chi ăn uống mẫu', 'amount' => '100000.000'],
                ] as $entry) {
                    Transaction::recordForCurrency('VND', [
                        'created_by_user_id' => $user->id,
                        'finance_scope_id' => $scope->id,
                        'account_id' => $entry['account']->id,
                        'sub_category_id' => $entry['category']->id,
                        'type' => $entry['type'],
                        'status' => 'settled',
                        'name' => $entry['name'],
                        'amount' => $entry['amount'],
                        'transaction_date' => now()->toDateString(),
                    ]);
                }

                Budget::create([
                    'created_by_user_id' => $user->id,
                    'finance_scope_id' => $scope->id,
                    'sub_category_id' => $food->id,
                    'scope_key' => Budget::scopeKeyFor(null, $food->id),
                    'period_start' => now()->startOfMonth()->toDateString(),
                    'amount' => '3000000.000',
                    'currency_snapshot' => 'VND',
                    'is_active' => true,
                ]);
                Goal::create([
                    'created_by_user_id' => $user->id,
                    'finance_scope_id' => $scope->id,
                    'account_id' => $bank->id,
                    'name' => 'Quỹ dự phòng mẫu',
                    'opening_amount' => '1000000.000',
                    'target_amount' => '20000000.000',
                    'deposit_amount' => '0.000',
                    'target_date' => now()->addMonths(6)->toDateString(),
                    'status' => 'active',
                ]);
            });
        }
    }
}
