<?php

namespace Tests\Feature\Cashbook;

use App\Http\Requests\Projects\StoreProjectTransactionRequest;
use App\Http\Requests\Transactions\StoreTransactionRequest;
use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ReceiptConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_and_project_receipt_rules_use_configured_size_and_mime_types(): void
    {
        config(['finmanage.receipts.max_file_kib' => 1, 'finmanage.receipts.allowed_types' => ['application/pdf']]);
        foreach ([StoreTransactionRequest::transactionRules(), StoreProjectTransactionRequest::transactionRules()] as $rules) {
            $validate = fn ($file) => Validator::make(['receipt' => $file], ['receipt' => $rules['receipt']]);
            $this->assertTrue($validate(UploadedFile::fake()->create('big.pdf', 2, 'application/pdf'))->fails());
            $this->assertTrue($validate(UploadedFile::fake()->image('image.png'))->fails());
            $this->assertFalse($validate(UploadedFile::fake()->create('small.pdf', 1, 'application/pdf'))->fails());
        }
    }

    public function test_personal_receipt_rejects_a_file_above_the_configured_limit(): void
    {
        config(['finmanage.receipts.max_file_kib' => 1, 'finmanage.receipts.allowed_types' => ['application/pdf']]);
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Wallet', 'opening_balance' => 0, 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Leaf', 'is_active' => true]);
        $this->actingAs($user)->post('/personal/finance/transactions', [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Configured limit', 'amount' => '10', 'transaction_date' => '2026-11-30',
            'receipt' => UploadedFile::fake()->create('big.pdf', 2, 'application/pdf'),
        ])->assertSessionHasErrors('receipt');
        $this->assertDatabaseMissing('transactions', ['name' => 'Configured limit']);
    }
}
