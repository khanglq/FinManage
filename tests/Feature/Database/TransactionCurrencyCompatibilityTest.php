<?php

namespace Tests\Feature\Database;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TransactionCurrencyCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_reader_never_infers_missing_snapshot_from_account(): void
    {
        $transaction = new Transaction;
        $transaction->setRelation('account', new Account(['currency' => 'VND']));
        $reader = app(TransactionCurrencyReader::class);

        $this->assertNull($reader->resolve($transaction));
        $transaction->setRelation('account', null);
        $this->assertNull($reader->resolve($transaction));
    }

    public function test_personal_transaction_reader_uses_snapshot_and_marks_missing_currency_unknown(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $otherScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($other);
        $account = Account::create(['finance_scope_id' => $scope->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $otherScope->update(['currency_code' => 'USD']);
        $otherAccount = Account::create(['finance_scope_id' => $otherScope->id, 'name' => 'Other', 'currency' => 'USD']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Leaf', 'depth' => 1, 'path' => '/test/']);
        $otherCategory = Category::create(['finance_scope_id' => $otherScope->id, 'name' => 'Other', 'type' => 'expense']);
        $otherLeaf = SubCategory::create(['finance_scope_id' => $otherScope->id, 'category_id' => $otherCategory->id, 'name' => 'Other', 'depth' => 1, 'path' => '/other/']);

        foreach ([['Legacy', $scope, $account, $leaf], ['Snapshot', $scope, $account, $leaf], ['Private', $otherScope, $otherAccount, $otherLeaf]] as [$name, $ownerScope, $ownerAccount, $ownerLeaf]) {
            $transaction = Transaction::create([
                'finance_scope_id' => $ownerScope->id,
                'account_id' => $ownerAccount->id,
                'sub_category_id' => $ownerLeaf->id,
                'type' => 'expense',
                'status' => 'settled',
                'name' => $name,
                'amount' => '10',
                'transaction_date' => '2026-11-28',
            ]);
            if ($name === 'Snapshot') {
                DB::table('transactions')->where('id', $transaction->id)->update(['currency_snapshot' => 'USD']);
            } elseif ($name === 'Legacy') {
                DB::table('transactions')->where('id', $transaction->id)->update(['currency_snapshot' => null]);
            }
        }

        $response = $this->actingAs($user)->get('/personal/finance/transactions');
        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Personal/Transactions/Index')
            ->has('items.data', 2)
            ->where('unknown_currency_count', 1)
            ->missing('summary_by_currency.UNKNOWN')
            ->where('summary_by_currency.USD.expense_total', '10.000')
            ->where('summary', null)
        );
        $rows = collect($response->viewData('page')['props']['items']['data'])->keyBy('name');
        $this->assertNull(data_get($rows['Legacy'], 'resolved_currency'));
        $this->assertSame('USD', data_get($rows['Snapshot'], 'resolved_currency'));
        $this->assertFalse($rows->has('Private'));
    }

    public function test_personal_transaction_with_missing_currency_snapshot_is_not_assigned_a_currency(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['finance_scope_id' => $scope->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Leaf', 'depth' => 1, 'path' => '/test/']);

        $this->actingAs($user)->post('/personal/finance/transactions', [
            'account_id' => $account->id,
            'sub_category_id' => $leaf->id,
            'type' => 'expense',
            'name' => 'Legacy writer',
            'amount' => '125',
            'transaction_date' => '2026-11-28',
        ])->assertRedirect();

        $transactions = Transaction::query()->where('name', 'Legacy writer')->get();
        $this->assertCount(1, $transactions);
        // Simulate a row written before the snapshot column was introduced.
        DB::table('transactions')->where('id', $transactions->first()->id)->update(['currency_snapshot' => null]);
        $transactions->first()->refresh();
        $this->assertNull($transactions->first()->currency_snapshot);
        $this->assertNull(app(TransactionCurrencyReader::class)->resolve($transactions->first()));
    }

    public function test_new_personal_transaction_records_account_currency_snapshot(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['currency_code' => 'USD']);
        $account = Account::create(['finance_scope_id' => $scope->id, 'name' => 'Dollar wallet', 'currency' => 'USD']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Leaf', 'depth' => 1, 'path' => '/test/']);
        $this->actingAs($user)->post('/personal/finance/transactions', [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'type' => 'expense', 'name' => 'USD snapshot', 'amount' => '5.25', 'transaction_date' => '2026-11-28',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['name' => 'USD snapshot', 'currency_snapshot' => 'USD']);
    }

    public function test_new_transaction_rejects_account_without_a_currency(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['finance_scope_id' => $scope->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Leaf']);
        DB::table('accounts')->where('id', $account->id)->update(['currency' => null]);
        $this->expectException(ValidationException::class);
        Transaction::create(['finance_scope_id' => $scope->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Unknown currency', 'amount' => '10',
            'transaction_date' => '2026-11-28']);
    }
}
