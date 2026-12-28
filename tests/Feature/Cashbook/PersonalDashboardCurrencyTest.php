<?php

namespace Tests\Feature\Cashbook;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalDashboardCurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_does_not_infer_missing_historical_currency_or_show_incomplete_balance(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'VND', 'opening_balance' => '1000', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Expense']);
        foreach (['100', '50'] as $amount) {
            $transaction = \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
                'status' => 'settled', 'name' => 'Expense '.$amount, 'amount' => $amount, 'transaction_date' => '2026-11-30']);
        }
        DB::table('transactions')->where('id', $transaction->id)->update(['currency_snapshot' => null]);

        $this->actingAs($user)->get('/personal/finance')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('unknown_currency_count', 1)->where('unknown_account_currency_count', 0)
            ->where('summary', null)->where('summary_by_currency.VND.expense_total', '100.000')
            ->where('summary_by_currency.VND.balance', null));
    }

    public function test_dashboard_does_not_assign_default_currency_to_unknown_account(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Unknown', 'opening_balance' => '500', 'currency' => null]);
        DB::table('accounts')->where('id', $account->id)->update(['currency' => null]);
        $this->actingAs($user)->get('/personal/finance')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('unknown_account_currency_count', 1)->where('summary', null)->where('summary_by_currency', []));
    }

    public function test_personal_dashboard_never_combines_currency_balances(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $vnd = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'VND', 'opening_balance' => '1000', 'currency' => 'VND']);
        $scope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'USD', 'opening_balance' => '20', 'currency' => 'USD']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Expense']);
        foreach ([[$vnd, '100', 'settled'], [$usd, '5.25', 'settled'], [$usd, '40', 'pending']] as [$account, $amount, $status]) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
                'type' => 'expense', 'status' => $status, 'name' => 'Expense', 'amount' => $amount,
                'transaction_date' => '2026-11-30']);
        }
        $vnd->delete();
        $this->actingAs($user)->get('/personal/finance')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('summary_by_currency', 2)->where('summary', null)
            ->where('summary_by_currency.USD.opening_balance', '20.000')
            ->where('summary_by_currency.USD.expense_total', '5.250')
            ->where('summary_by_currency.USD.balance', '14.750')
            ->where('summary_by_currency.VND.opening_balance', '1000.000')
            ->where('summary_by_currency.VND.expense_total', '100.000')
            ->where('summary_by_currency.VND.balance', '900.000'));
        $this->get('/personal/finance/transactions')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary', null)->has('summary_by_currency', 2)
            ->where('summary_by_currency.USD.expense_total', '5.250')
            ->where('summary_by_currency.USD.balance', '-5.250')
            ->where('summary_by_currency.VND.expense_total', '100.000')
            ->where('summary_by_currency.VND.balance', '-100.000'));
    }
}
