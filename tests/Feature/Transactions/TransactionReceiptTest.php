<?php

namespace Tests\Feature\Transactions;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TransactionReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaction_can_store_and_download_receipt(): void
    {
        [$user, $account, $subCategory] = $this->transactionDependencies();

        $this->actingAs($user)->post('/organizations/default-organization/transactions', [
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'income',
            'name' => 'Client payment',
            'amount' => '1200.000',
            'transaction_date' => '2026-07-10',
            'receipt' => $this->upload('receipt.pdf'),
        ])->assertRedirect();

        $transaction = Transaction::query()->where('name', 'Client payment')->firstOrFail();

        $this->assertNotNull($transaction->receipt_path);
        $this->assertStringStartsWith('receipt-staging/objects/', $transaction->receipt_path);
        $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $transaction->id, 'storage_path' => $transaction->receipt_path]);
        $this->assertSame('receipt.pdf', $transaction->receipt_original_name);
        $this->assertTrue(Storage::disk('local')->exists($transaction->receipt_path));
        $this->assertFalse(File::exists(public_path($transaction->receipt_path)));

        $this->actingAs($user)
            ->get("/organizations/default-organization/transactions/{$transaction->id}/receipt")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

    }

    public function test_transaction_cannot_download_unregistered_legacy_receipt_paths(): void
    {
        [$user, $account, $subCategory] = $this->transactionDependencies();
        $relativePath = 'upload/income/legacy-receipt.pdf';

        foreach (['/'.$relativePath, 'public/'.$relativePath] as $storedPath) {
            $transaction = Transaction::create([
                'created_by_user_id' => $user->id,
                'finance_scope_id' => $account->finance_scope_id,
                'account_id' => $account->id,
                'sub_category_id' => $subCategory->id,
                'global_sub_category_id' => $subCategory->id,
                'type' => 'income',
                'status' => 'paid',
                'name' => 'Legacy receipt path',
                'amount' => '1200.000',
                'transaction_date' => '2026-07-10',
                'receipt_path' => $storedPath,
                'receipt_original_name' => 'legacy-receipt.pdf',
                'receipt_mime' => 'application/pdf',
                'receipt_size' => 10,
            ]);

            $this->actingAs($user)
                ->get("/organizations/default-organization/transactions/{$transaction->id}/receipt")
                ->assertNotFound();
        }
    }

    public function test_updating_receipt_replaces_previous_file(): void
    {
        [$user, $account, $subCategory, $role] = $this->transactionDependencies();
        $expenseCategory = Category::create(['finance_scope_id' => $account->finance_scope_id, 'name' => 'Expense', 'type' => 'expense']);
        $expenseSubCategory = SubCategory::create(['finance_scope_id' => $account->finance_scope_id, 'category_id' => $expenseCategory->id, 'name' => 'Office']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $expenseCategory->id]);

        $this->actingAs($user)->post('/organizations/default-organization/transactions', [
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'income',
            'name' => 'Initial receipt',
            'amount' => '1200.000',
            'transaction_date' => '2026-07-10',
            'receipt' => $this->upload('old-receipt.png'),
        ])->assertRedirect();

        $transaction = Transaction::query()->where('name', 'Initial receipt')->firstOrFail();
        $oldPath = $transaction->receipt_path;

        $this->actingAs($user)->put("/organizations/default-organization/transactions/{$transaction->id}", [
            'account_id' => $account->id,
            'sub_category_id' => $expenseSubCategory->id,
            'type' => 'expense',
            'name' => 'Updated receipt',
            'amount' => '1300.000',
            'transaction_date' => '2026-07-11',
            'receipt' => $this->upload('new-receipt.pdf'),
        ])->assertRedirect();

        $transaction->refresh();

        $this->assertNotSame($oldPath, $transaction->receipt_path);
        $this->assertStringStartsWith('receipt-staging/objects/', $transaction->receipt_path);
        $this->assertSame('new-receipt.pdf', $transaction->receipt_original_name);
        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        $this->assertTrue(Storage::disk('local')->exists($transaction->receipt_path));
        $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $transaction->id, 'storage_path' => $oldPath]);
        $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $transaction->id, 'storage_path' => $transaction->receipt_path]);
    }

    /**
     * @return array{User, Account, SubCategory, Role}
     */
    private function transactionDependencies(): array
    {
        $tag = (string) Str::uuid();
        $user = User::factory()->create(['status' => 'active']);
        $scope = app(DefaultOrganizationScopeService::class)->getOrCreate();
        foreach (['transactions.view', 'transactions.create', 'transactions.update'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'receipt-'.$tag, 'slug' => 'receipt-'.$tag, 'guard_name' => 'web', 'is_system' => false]);
        $role->givePermissionTo(['transactions.view', 'transactions.create', 'transactions.update']);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $scope, $role->id);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Bank '.$tag, 'currency' => 'VND', 'opening_balance' => '0.000', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Income '.$tag, 'type' => 'income', 'is_active' => true]);
        $subCategory = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Client', 'depth' => 1, 'path' => '/'.$tag.'/', 'is_active' => true]);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        config(['filesystems.disks.local.root' => base_path('.local-work/b06-receipt-tests/'.$tag.'/private')]);
        app('filesystem')->forgetDisk('local');

        return [$user, $account, $subCategory, $role];
    }

    private function upload(string $name): UploadedFile
    {
        $root = base_path('.local-work/b06-receipt-input/'.Str::uuid());
        mkdir($root, 0777, true);
        $path = $root.'/'.$name;
        $bytes = str_ends_with($name, '.pdf') ? "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n" : base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl1sAAAAASUVORK5CYII=');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, str_ends_with($name, '.pdf') ? 'application/pdf' : 'image/png', null, true);
    }
}
