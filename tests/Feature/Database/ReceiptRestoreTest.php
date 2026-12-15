<?php

namespace Tests\Feature\Database;

use App\Models\Account;
use App\Models\Category;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReceiptRestoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_restored_receipt_can_be_read_only_by_a_project_member_with_permission(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $outsider = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Receipt project', 'code' => 'RECEIPT']);
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'receipt-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.view');
        $viewer->roles()->attach($role->id, ['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $viewer->id, 'status' => 'active']);

        $category = Category::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'Expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $project->finance_scope_id,
            'project_id' => $project->id,
            'category_id' => $category->id,
            'name' => 'Travel',
            'depth' => 1,
            'path' => '/pending/',
        ]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $leaf->id],
        ]);

        $account = Account::create(['finance_scope_id' => $project->finance_scope_id, 'created_by_user_id' => $owner->id, 'project_id' => $project->id, 'name' => 'Wallet']);
        $receiptId = (string) Str::uuid();
        $receiptPath = 'receipt-staging/objects/'.$receiptId.'.bin';
        $transaction = Transaction::create(['finance_scope_id' => $project->finance_scope_id,
            'created_by_user_id' => $owner->id,
            'project_id' => $project->id,
            'account_id' => $account->id,
            'sub_category_id' => $leaf->id,
            'project_sub_category_id' => $leaf->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Invoice',
            'amount' => '100',
            'transaction_date' => '2026-11-28',
            'receipt_path' => $receiptPath,
            'receipt_original_name' => 'receipt.pdf',
            'receipt_mime' => 'application/pdf',
        ]);

        $originalDisk = config('filesystems.disks.local.root');
        $testRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'finmanage-w01-receipt-'.Str::uuid();
        mkdir($testRoot.'/snapshot', 0777, true);
        mkdir($testRoot.'/restored/receipt-staging/objects', 0777, true);
        file_put_contents($testRoot.'/snapshot/receipt.pdf', "%PDF-1.4\nSynthetic W01 receipt\n%%EOF\n");
        copy($testRoot.'/snapshot/receipt.pdf', $testRoot.'/restored/'.$receiptPath);
        \Illuminate\Support\Facades\DB::table('receipt_objects')->insert([
            'id' => $receiptId, 'finance_scope_id' => $project->finance_scope_id, 'transaction_id' => $transaction->id,
            'storage_path' => $receiptPath, 'file_digest' => hash_file('sha256', $testRoot.'/snapshot/receipt.pdf'),
            'file_size' => filesize($testRoot.'/snapshot/receipt.pdf'), 'mime' => 'application/pdf', 'original_name' => 'receipt.pdf',
            'expires_at' => now()->addHours(48), 'linked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            config(['filesystems.disks.local.root' => $testRoot.'/restored']);
            \Illuminate\Support\Facades\Storage::forgetDisk('local');
            $response = $this->actingAs($viewer)
                ->get("/projects/{$project->code}/transactions/{$transaction->id}/receipt")
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');

            $this->assertSame(
                hash_file('sha256', $testRoot.'/snapshot/receipt.pdf'),
                hash_file('sha256', $response->baseResponse->getFile()->getPathname()),
            );

            $this->actingAs($outsider)
                ->get("/projects/{$project->code}/transactions/{$transaction->id}/receipt")
                ->assertNotFound();
        } finally {
            config(['filesystems.disks.local.root' => $originalDisk]);
            \Illuminate\Support\Facades\Storage::forgetDisk('local');
        }
    }
}
