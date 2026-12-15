<?php

namespace Tests\Feature\Cashbook;

use App\Models\Account;
use App\Models\Category;
use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\TransactionReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReceiptFailureAtomicityTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_receipt_refuses_a_legacy_path_that_escapes_private_storage(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Item']);
        $marker = 'receipt-outside-private-'.\Illuminate\Support\Str::random(12).'.txt';
        \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('app/private'));
        file_put_contents(storage_path('app/'.$marker), 'private test marker');
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Receipt', 'amount' => '100', 'transaction_date' => '2026-11-30',
            'receipt_path' => '../'.$marker, 'receipt_original_name' => 'receipt.txt']);
        $this->actingAs($user)->get('/personal/finance/transactions/'.$transaction->id.'/receipt')->assertNotFound();
    }

    public function test_personal_create_and_edit_roll_back_when_receipt_storage_fails(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Wallet', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Item', 'is_active' => true]);
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Original', 'amount' => '100', 'transaction_date' => '2026-11-30']);
        $this->mock(TransactionReceiptService::class)->shouldReceive('store')->twice()->andThrow(new \RuntimeException('simulated file failure'));
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'New name', 'amount' => '200', 'transaction_date' => '2026-11-30'];
        $this->actingAs($user)->postJson('/personal/finance/transactions', $payload)->assertStatus(500);
        $this->assertDatabaseMissing('transactions', ['name' => 'New name']);
        $this->putJson('/personal/finance/transactions/'.$transaction->id, $payload)->assertStatus(500);
        $this->assertSame('Original', $transaction->fresh()->name);
        $this->assertSame('100.000', $transaction->fresh()->amount);
    }

    public function test_global_create_and_edit_roll_back_when_receipt_storage_fails(): void
    {
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Item']);
        $user = $this->authorizeAsAdmin(User::factory()->create());
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '0', 'currency' => 'VND']);
        $scope = app(DefaultOrganizationScopeService::class)->getOrCreate();
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'receipt-writer',
            'slug' => 'receipt-writer', 'guard_name' => 'web', 'is_system' => false]);
        $role->givePermissionTo(['transactions.create', 'transactions.update']);
        app(PermissionProvider::class)->assignRole($user, $scope, $role->id);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $transaction = Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'account_id' => $account->id,
            'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Global original', 'amount' => '100', 'transaction_date' => '2026-11-30']);
        $this->mock(TransactionReceiptService::class)->shouldReceive('store')->twice()->andThrow(new \RuntimeException('simulated file failure'));
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Global changed', 'amount' => '200', 'transaction_date' => '2026-11-30'];
        $this->actingAs($user)->postJson('/organizations/default-organization/transactions', $payload)->assertStatus(500);
        $this->assertDatabaseMissing('transactions', ['name' => 'Global changed']);
        $this->putJson('/organizations/default-organization/transactions/'.$transaction->id, $payload)->assertStatus(500);
        $this->assertSame('Global original', $transaction->fresh()->name);
    }

    public function test_rollback_does_not_delete_the_previous_receipt(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Wallet', 'opening_balance' => '0', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Item']);
        config(['filesystems.disks.local.root' => base_path('.local-work/receipt-rollback-tests/'.\Illuminate\Support\Str::uuid())]);
        Storage::forgetDisk('local');
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Receipt', 'amount' => '100',
            'transaction_date' => '2026-11-30']);
        $transaction = app(TransactionReceiptService::class)->store($transaction, UploadedFile::fake()->createWithContent(
            'old.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n"
        ));
        $oldPath = $transaction->receipt_path;
        $newPath = null;
        try {
            DB::transaction(function () use ($transaction, &$newPath): void {
                $updated = app(TransactionReceiptService::class)->store($transaction, UploadedFile::fake()->createWithContent('new.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n"));
                $newPath = $updated->receipt_path;
                throw new \RuntimeException('simulate database rollback');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('simulate database rollback', $exception->getMessage());
        }
        $this->assertSame($oldPath, $transaction->fresh()->receipt_path);
        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        $this->assertNotNull($newPath);
        $this->assertTrue(Storage::disk('local')->exists($newPath));
        $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $transaction->id, 'storage_path' => $oldPath]);
        $this->assertDatabaseMissing('receipt_objects', ['transaction_id' => $transaction->id, 'storage_path' => $newPath]);
    }
}
