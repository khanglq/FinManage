<?php

namespace Tests\Feature\Cashbook;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalArchivedAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_accounts_stay_in_history_but_cannot_be_used_for_new_transactions(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create([
            'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Archived wallet', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true,
        ]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expenses', 'type' => 'expense']);
        $leaf = SubCategory::create([
            'finance_scope_id' => $scope->id, 'category_id' => $category->id,
            'name' => 'Food', 'depth' => 1, 'path' => '/test/',
        ]);
        $transaction = Transaction::create([
            'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
            'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Historical purchase', 'amount' => '100',
            'transaction_date' => '2026-11-29',
        ]);

        $account->delete();
        $this->actingAs($user)->get('/personal/finance/transactions')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('accounts', 0)
                ->where('items.data.0.id', $transaction->id)
                ->where('items.data.0.account.name', 'Archived wallet'));

        $this->post('/personal/finance/transactions', [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'type' => 'expense', 'name' => 'New purchase', 'amount' => '10',
            'transaction_date' => '2026-11-29',
        ])->assertSessionHasErrors('account_id');
        $this->assertSame(1, Transaction::where('finance_scope_id', $scope->id)->count());

        $this->put('/personal/finance/transactions/'.$transaction->id, [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'type' => 'expense', 'name' => 'Updated historical purchase', 'amount' => '100',
            'transaction_date' => '2026-11-29',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Updated historical purchase', $transaction->fresh()->name);
    }

    public function test_inactive_account_cannot_be_used_for_a_new_transaction(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create([
            'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Inactive wallet', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => false,
        ]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Food', 'depth' => 1, 'path' => '/test/']);

        $this->actingAs($user)->get('/personal/finance/transactions')
            ->assertInertia(fn (Assert $page) => $page->has('accounts', 0));
        $this->post('/personal/finance/transactions', [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'type' => 'expense', 'name' => 'New purchase', 'amount' => '10',
            'transaction_date' => '2026-11-29',
        ])->assertSessionHasErrors('account_id');
        $this->assertSame(0, Transaction::where('finance_scope_id', $scope->id)->count());
    }
}
