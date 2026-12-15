<?php

namespace Tests\Unit\Imports;

use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReceiptStoredFileTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_registered_file_cannot_be_read(): void
    {
        [$transaction, $path] = $this->storedReceipt();
        $missingPath = 'receipt-staging/objects/'.Str::uuid().'.bin';
        DB::table('receipt_objects')->where('transaction_id', $transaction->id)->update(['storage_path' => $missingPath]);
        $transaction->forceFill(['receipt_path' => $missingPath])->save();
        $this->assertNull(app(TransactionReceiptService::class)->resolvePath($transaction->receipt_path, $transaction));
        $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $transaction->id, 'storage_path' => $transaction->receipt_path]);
        $this->assertFileExists($path);
    }

    public function test_truncated_registered_file_cannot_be_read(): void
    {
        [$transaction, $path] = $this->storedReceipt();
        file_put_contents($path, 'truncated');
        $this->assertNull(app(TransactionReceiptService::class)->resolvePath($transaction->receipt_path, $transaction));
        $this->assertFileExists($path);
    }

    public function test_changed_bytes_of_the_same_size_cannot_be_read(): void
    {
        [$transaction, $path] = $this->storedReceipt();
        $contents = file_get_contents($path);
        $contents[0] = $contents[0] === 'X' ? 'Y' : 'X';
        file_put_contents($path, $contents);
        $this->assertNull(app(TransactionReceiptService::class)->resolvePath($transaction->receipt_path, $transaction));
        $this->assertFileExists($path);
    }

    public function test_retry_of_same_attachment_reuses_registered_file(): void
    {
        [$transaction, $path, $upload] = $this->storedReceipt();
        $firstPath = $transaction->receipt_path;
        $retried = app(TransactionReceiptService::class)->store($transaction, $upload);
        $this->assertSame($firstPath, $retried->receipt_path);
        $this->assertSame(1, DB::table('receipt_objects')->where('transaction_id', $transaction->id)->count());
        $this->assertSame(realpath($path), app(TransactionReceiptService::class)->resolvePath($firstPath, $retried));
    }

    public function test_corrupted_staged_replacement_does_not_publish_new_receipt_metadata(): void
    {
        [$transaction, $path, $upload] = $this->storedReceipt();
        $previousPath = $transaction->receipt_path;
        $store = app(\App\Services\Receipts\ReceiptStagingStore::class);
        $this->app->instance(\App\Services\Receipts\ReceiptStagingStore::class, new class($store) {
            public function __construct(private readonly \App\Services\Receipts\ReceiptStagingStore $store) {}

            public function stage(UploadedFile $file, int $scopeId, int $transactionId): array
            {
                $stage = $this->store->stage($file, $scopeId, $transactionId);
                file_put_contents(Storage::disk('local')->path($stage['storage_path']), 'corrupted');

                return $stage;
            }

            public function assertAttachable(string $id, int $scopeId, int $transactionId): array
            {
                return $this->store->assertAttachable($id, $scopeId, $transactionId);
            }
        });

        try {
            $replacement = new UploadedFile($upload->getRealPath(), 'replacement.png', 'image/png', null, true);
            app(TransactionReceiptService::class)->store($transaction, $replacement);
            $this->fail('Corrupted staged bytes must not be attached.');
        } catch (\RuntimeException) {
            $this->assertSame($previousPath, $transaction->fresh()->receipt_path);
            $this->assertSame(1, DB::table('receipt_objects')->where('transaction_id', $transaction->id)->count());
            $this->assertSame(realpath($path), app(TransactionReceiptService::class)->resolvePath($previousPath, $transaction->fresh()));
        }
    }

    private function storedReceipt(): array
    {
        $root = sys_get_temp_dir().'/receipt-stored-'.Str::uuid();
        mkdir($root, 0777, true);
        $input = $root.'/input.png';
        file_put_contents($input, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aB9sAAAAASUVORK5CYII='));
        config(['filesystems.disks.local.root' => $root.'/private', 'finmanage.import_csv.preview_ttl_hours' => 24,
            'finmanage.import_csv.staging_retention_hours' => 48]);
        Storage::forgetDisk('local');
        $user = User::factory()->create(['status' => 'active']);
        $scope = FinanceScope::create(['type' => 'personal', 'owner_user_id' => $user->id, 'created_by_user_id' => $user->id,
            'name' => 'Receipt scope', 'code' => 'receipt-'.Str::uuid(), 'status' => 'active']);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Receipt wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Receipt expense', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Receipt item']);
        $transaction = Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled', 'name' => 'Receipt transaction',
            'amount' => '100', 'transaction_date' => '2026-12-05']);
        $upload = new UploadedFile($input, 'receipt.png', 'image/png', null, true);
        $transaction = app(TransactionReceiptService::class)->store($transaction, $upload);
        return [$transaction, Storage::disk('local')->path($transaction->receipt_path), $upload];
    }
}
