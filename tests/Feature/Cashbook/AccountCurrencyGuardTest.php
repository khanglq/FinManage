<?php

namespace Tests\Feature\Cashbook;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountCurrencyGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_balance_respects_currency_precision(): void
    {
        foreach ([['VND', '10.5', '10'], ['USD', '0.001', '0.01']] as [$currency, $invalid, $valid]) {
            $user = User::factory()->create();
            app(PersonalFinanceScopeService::class)->getOrCreateForUser($user)->update(['currency_code' => $currency]);
            $payload = ['name' => 'Opening '.$currency, 'currency' => $currency];
            $this->actingAs($user)->postJson('/personal/finance/accounts', [...$payload, 'opening_balance' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('opening_balance');
            $this->post('/personal/finance/accounts', [...$payload, 'opening_balance' => $valid])->assertSessionHasNoErrors();
            $this->assertSame(1, Account::where('name', 'Opening '.$currency)->count());
        }
    }

    public function test_currency_cannot_change_even_before_use_or_after_a_voided_pending_transaction(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Wallet', 'opening_balance' => '0', 'currency' => 'VND']);
        $payload = ['name' => 'Wallet', 'opening_balance' => '0', 'currency' => 'USD'];
        $this->actingAs($user)->put('/personal/finance/accounts/'.$account->id, $payload)->assertSessionHasErrors('currency');
        $this->assertSame('VND', $account->fresh()->currency);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Leaf']);
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
            'type' => 'upcoming_expense', 'status' => 'pending', 'name' => 'Pending', 'amount' => '1',
            'transaction_date' => '2026-11-30']);
        $transaction->delete();
        $this->put('/personal/finance/accounts/'.$account->id, $payload)->assertSessionHasErrors('currency');
        $this->assertSame('VND', $account->fresh()->currency);
    }

    public function test_opening_balance_once_nonzero_permanently_locks_currency(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Wallet', 'opening_balance' => '100', 'currency' => 'VND']);
        $this->actingAs($user)->put('/personal/finance/accounts/'.$account->id,
            ['name' => 'Wallet', 'opening_balance' => '0', 'currency' => 'VND'])->assertSessionHasNoErrors();
        $this->put('/personal/finance/accounts/'.$account->id,
            ['name' => 'Wallet', 'opening_balance' => '0', 'currency' => 'USD'])->assertSessionHasErrors('currency');
        $this->assertSame('VND', $account->fresh()->currency);
    }
}
