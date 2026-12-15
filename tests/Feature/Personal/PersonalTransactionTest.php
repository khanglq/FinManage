<?php

namespace Tests\Feature\Personal;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PersonalTransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_transactions_exclude_archived_categories_from_new_entries_and_preserve_history(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Historical purchase', 'amount' => '100', 'transaction_date' => '2026-11-29']);
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Updated history', 'amount' => '100', 'transaction_date' => '2026-11-29'];
        $leaf->delete();
        $this->actingAs($user)->get('/personal/finance/transactions')
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->has('sub_categories', 0)
                ->where('items.data.0.sub_category.name', $leaf->name));
        $this->post('/personal/finance/transactions', $payload)->assertSessionHasErrors('sub_category_id');
        $this->put('/personal/finance/transactions/'.$transaction->id, $payload)->assertSessionHasNoErrors();
        $leaf->restore();
        $leaf->category->update(['is_active' => false]);
        $this->post('/personal/finance/transactions', $payload)->assertSessionHasErrors('sub_category_id');
        $this->get('/personal/finance/transactions')->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->has('sub_categories', 0));
    }

    public function test_personal_transaction_create_uses_owner_scope_and_ignores_payload_scope(): void
    {
        [$user, $scope, $account, $subCategory] = $this->personalFixture();
        $organizationScope = app(DefaultOrganizationScopeService::class)->getOrCreate();

        $this->actingAs($user)->post('/personal/finance/transactions', [
            'finance_scope_id' => $organizationScope->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'name' => 'Personal lunch',
            'amount' => '75000.000',
            'transaction_date' => '2026-07-05',
            'due_date' => null,
            'reference' => 'P-001',
            'description' => 'Personal expense',
        ])->assertRedirect();

        $this->assertDatabaseHas('transactions', [
            'finance_scope_id' => $scope->id,
            'project_id' => null,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'name' => 'Personal lunch',
            'status' => 'settled',
        ]);
    }

    public function test_personal_transaction_rejects_foreign_account_or_category(): void
    {
        [$userA, , $accountA, $subCategoryA] = $this->personalFixture('User A');
        [$userB, , $accountB, $subCategoryB] = $this->personalFixture('User B');

        $this->actingAs($userA)->post('/personal/finance/transactions', [
            'account_id' => $accountB->id,
            'sub_category_id' => $subCategoryA->id,
            'type' => 'expense',
            'name' => 'Invalid account',
            'amount' => '1000.000',
            'transaction_date' => '2026-07-05',
        ])->assertSessionHasErrors('account_id');

        $this->actingAs($userA)->post('/personal/finance/transactions', [
            'account_id' => $accountA->id,
            'sub_category_id' => $subCategoryB->id,
            'type' => 'expense',
            'name' => 'Invalid category',
            'amount' => '1000.000',
            'transaction_date' => '2026-07-05',
        ])->assertSessionHasErrors('sub_category_id');

        $this->assertSame(0, Transaction::query()->count());
        $this->assertTrue($userB->exists);
    }

    public function test_personal_upcoming_transaction_can_be_marked_paid_by_owner_only(): void
    {
        [$userA, $scopeA, $accountA, $subCategoryA] = $this->personalFixture('User A');
        [$userB] = $this->personalFixture('User B');

        $transaction = Transaction::create([
            'created_by_user_id' => $userA->id,
            'finance_scope_id' => $scopeA->id,
            'account_id' => $accountA->id,
            'sub_category_id' => $subCategoryA->id,
            'global_sub_category_id' => $subCategoryA->id,
            'type' => 'upcoming_expense',
            'status' => 'upcoming',
            'name' => 'Upcoming bill',
            'amount' => '100000.000',
            'transaction_date' => '2026-07-10',
            'due_date' => '2026-07-10',
        ]);

        $this->actingAs($userB)->post("/personal/finance/transactions/{$transaction->id}/pay")
            ->assertNotFound();

        $this->actingAs($userA)->post("/personal/finance/transactions/{$transaction->id}/pay")
            ->assertRedirect();

        $transaction->refresh();

        $this->assertSame('expense', $transaction->type);
        $this->assertSame('settled', $transaction->status);
        $this->assertSame($scopeA->id, $transaction->finance_scope_id);
    }

    public function test_scheduled_payment_records_actual_date_and_rejects_conflicting_replays(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
            'status' => 'upcoming', 'name' => 'Scheduled', 'amount' => '50000', 'transaction_date' => now()->toDateString()]);
        $url = "/personal/finance/transactions/{$transaction->id}/pay";
        $date = now()->subDays(2)->toDateString();
        $this->actingAs($user)->postJson($url, ['payment_date' => now()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_date');
        $this->assertSame('upcoming', $transaction->fresh()->status);
        $this->post($url, ['account_id' => $account->id, 'payment_date' => $date])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($date, $transaction->fresh()->transaction_date->toDateString());
        $this->post($url, ['account_id' => $account->id, 'payment_date' => $date])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, ['account_id' => $account->id, 'payment_date' => now()->subDay()->toDateString()])
            ->assertSessionHasErrors('transaction');
        $this->assertSame($date, $transaction->fresh()->transaction_date->toDateString());
    }

    public function test_cancelled_upcoming_item_cannot_be_marked_paid(): void
    {
        [$user, $scope, $account, $category] = $this->personalFixture();
        $transaction = Transaction::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'account_id' => $account->id,
            'sub_category_id' => $category->id,
            'type' => 'upcoming_expense',
            'status' => 'cancelled',
            'name' => 'Cancelled bill',
            'amount' => '30000',
            'transaction_date' => '2026-11-29',
        ]);

        $this->actingAs($user)->post("/personal/finance/transactions/{$transaction->id}/pay")
            ->assertSessionHasErrors('transaction');
        $this->assertSame('cancelled', $transaction->fresh()->status);
        $this->assertSame('upcoming_expense', $transaction->fresh()->type);
    }

    public function test_voided_personal_transaction_remains_in_history_but_not_in_totals(): void
    {
        [$user, $scope, $account, $category] = $this->personalFixture();
        $transaction = Transaction::create([
            'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $category->id, 'global_sub_category_id' => $category->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Voided purchase',
            'amount' => '1000', 'transaction_date' => '2026-11-29',
        ]);

        $this->actingAs($user)->delete("/personal/finance/transactions/{$transaction->id}")->assertSessionHasNoErrors();
        $this->assertSoftDeleted('transactions', ['id' => $transaction->id]);
        $this->get('/personal/finance/transactions')->assertInertia(fn ($page) => $page
            ->where('items.data.0.id', $transaction->id)
            ->where('items.data.0.is_voided', true)
            ->where('summary.expense_total', '0.000'));
        $this->get('/personal/finance/accounts')->assertInertia(fn ($page) => $page
            ->where('accounts.0.current_balance', '100000.000'));
    }

    public function test_voided_receipt_is_readable_only_in_the_owners_scope(): void
    {
        [$owner, $scope, $account, $category] = $this->personalFixture('Receipt owner');
        [$other] = $this->personalFixture('Other user');
        $receiptId = (string) \Illuminate\Support\Str::uuid();
        $path = 'receipt-staging/objects/'.$receiptId.'.bin';
        $root = sys_get_temp_dir().'/personal-receipt-'.$receiptId;
        mkdir($root.'/receipt-staging/objects', 0777, true);
        config(['filesystems.disks.local.root' => $root]);
        \Illuminate\Support\Facades\Storage::forgetDisk('local');
        file_put_contents($root.'/'.$path, '%PDF-1.4 synthetic receipt');
        $transaction = Transaction::create([
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $category->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Receipt',
            'amount' => '1000', 'transaction_date' => '2026-11-29',
            'receipt_path' => $path, 'receipt_mime' => 'application/pdf', 'receipt_original_name' => 'receipt.pdf',
        ]);
        \Illuminate\Support\Facades\DB::table('receipt_objects')->insert([
            'id' => $receiptId, 'finance_scope_id' => $scope->id, 'transaction_id' => $transaction->id,
            'storage_path' => $path, 'file_digest' => hash_file('sha256', $root.'/'.$path),
            'file_size' => filesize($root.'/'.$path), 'mime' => 'application/pdf', 'original_name' => 'receipt.pdf',
            'expires_at' => now()->addHours(48), 'linked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($owner)->delete("/personal/finance/transactions/{$transaction->id}")->assertSessionHasNoErrors();
        $this->get("/personal/finance/transactions/{$transaction->id}/receipt")->assertOk();
        $this->actingAs($other)->get("/personal/finance/transactions/{$transaction->id}/receipt")->assertNotFound();
    }

    /**
     * @return array{0: User, 1: FinanceScope, 2: Account, 3: SubCategory}
     */
    private function personalFixture(string $name = 'Personal User'): array
    {
        $user = User::factory()->create(['name' => $name]);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'name' => "{$name} Wallet",
            'opening_balance' => '100000.000',
        ]);
        $category = Category::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'name' => 'Personal Spending',
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'category_id' => $category->id,
            'name' => 'Food',
        ]);

        return [$user, $scope, $account, $subCategory];
    }
}
