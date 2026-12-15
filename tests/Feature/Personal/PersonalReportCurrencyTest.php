<?php

namespace Tests\Feature\Personal;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalReportCurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_separates_currencies_and_excludes_unsettled_and_unknown_amounts(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $sub = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Food']);
        foreach ([['VND', '100', 'settled'], ['USD', '5.25', 'settled'], ['USD', '10', 'upcoming'], [null, '50', 'settled']] as [$currency, $amount, $status]) {
            $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Account '.uniqid(), 'currency' => $currency, 'opening_balance' => '0']);
            $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id, 'sub_category_id' => $sub->id, 'global_sub_category_id' => $sub->id, 'type' => 'expense', 'status' => $status, 'name' => 'Expense '.$amount, 'amount' => $amount, 'transaction_date' => '2026-07-01']);
            if ($currency === null) {
                \Illuminate\Support\Facades\DB::table('transactions')->where('id', $transaction->id)->update(['currency_snapshot' => null]);
            }
        }

        $this->actingAs($user)->get('/personal/finance/reports')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/Reports')
                ->where('summary', null)
                ->where('summary_by_currency.VND.expense_total', '100.000')
                ->where('summary_by_currency.USD.expense_total', '5.250')
                ->where('unknown_currency_count', 1)
                ->has('rows', 2));
    }
}
