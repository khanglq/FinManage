<?php

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_delete_soft_deletes_without_deleting_transactions(): void
    {
        $user = User::factory()->create();
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '0.000']);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Salary', 'type' => 'income']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Monthly Salary']);
        $transaction = Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'income',
            'status' => 'settled',
            'name' => 'Salary',
            'amount' => '1000.000',
            'transaction_date' => now()->toDateString(),
        ]);
        $this->authorizeAsAdmin($user);
        $this->authorizeDefaultOrganizationForTest($user, ['accounts.delete']);

        $this->actingAs($user)->delete('/organizations/default-organization/accounts/'.$account->id)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSoftDeleted('accounts', ['id' => $account->id]);
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'account_id' => $account->id]);
    }
}
