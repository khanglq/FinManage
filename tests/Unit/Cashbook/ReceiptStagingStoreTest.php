<?php

namespace Tests\Unit\Cashbook;

use App\Services\Receipts\ReceiptStagingStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ReceiptStagingStoreTest extends TestCase
{
    public function test_rejects_disallowed_content_before_creating_a_stage(): void
    {
        $root = base_path('.local-work/b05-stage-tests/'.Str::uuid());
        mkdir($root, 0777, true);
        $input = $root.'/input.txt';
        $file = fopen($input, 'xb');
        fwrite($file, 'not an image or document');
        fclose($file);
        config(['filesystems.disks.local.root' => $root.'/private', 'finmanage.receipts.allowed_types' => ['image/png'],
            'finmanage.import_csv.preview_ttl_hours' => 24, 'finmanage.import_csv.staging_retention_hours' => 48]);
        app('filesystem')->forgetDisk('local');
        try {
            app(ReceiptStagingStore::class)->stage(new UploadedFile($input, 'fake.png', 'image/png', null, true), 12, 34);
            self::fail('Unapproved MIME must be refused.');
        } catch (RuntimeException) {
            self::assertDirectoryDoesNotExist($root.'/private/receipt-staging');
        }
    }

    public function test_rejects_corrupt_or_missing_staged_bytes_without_deleting_them(): void
    {
        $root = base_path('.local-work/b05-stage-tests/'.Str::uuid());
        $id = (string) Str::uuid();
        mkdir($root.'/private/receipt-staging/manifests', 0777, true);
        mkdir($root.'/private/receipt-staging/objects', 0777, true);
        config(['filesystems.disks.local.root' => $root.'/private']);
        app('filesystem')->forgetDisk('local');
        $data = ['id' => $id, 'finance_scope_id' => 12, 'transaction_id' => 34,
            'storage_path' => 'receipt-staging/objects/'.$id.'.bin', 'file_digest' => hash('sha256', 'original'),
            'file_size' => 8, 'mime' => 'text/plain', 'original_name' => 'receipt.txt',
            'expires_at' => '2099-01-01T00:00:00+00:00'];
        $file = fopen($root.'/private/receipt-staging/manifests/'.$id.'.json', 'xb');
        fwrite($file, json_encode($data, JSON_THROW_ON_ERROR));
        fclose($file);
        $store = app(ReceiptStagingStore::class);
        self::assertSame('missing', $store->describe($id, false)['state']);
        $file = fopen($root.'/private/'.$data['storage_path'], 'xb');
        fwrite($file, 'modified');
        fclose($file);
        self::assertSame('corrupt', $store->describe($id, false)['state']);
        try {
            $store->assertAttachable($id, 12, 34);
            self::fail('Corrupt bytes must not be attached.');
        } catch (RuntimeException) {
            self::assertFileExists($root.'/private/'.$data['storage_path']);
        }
    }

    public function test_staged_receipt_is_bound_to_scope_and_transaction_and_expires_without_deletion(): void
    {
        $root = base_path('.local-work/b05-stage-tests/'.Str::uuid());
        mkdir($root, 0777, true);
        $input = $root.'/input.png';
        $file = fopen($input, 'xb');
        fwrite($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aB9sAAAAASUVORK5CYII='));
        fclose($file);
        config(['filesystems.disks.local.root' => $root.'/private', 'finmanage.import_csv.preview_ttl_hours' => 24,
            'finmanage.import_csv.staging_retention_hours' => 48]);
        app('filesystem')->forgetDisk('local');
        Carbon::setTestNow('2026-12-01 00:00:00');
        try {
            $store = app(ReceiptStagingStore::class);
            $stage = $store->stage(new UploadedFile($input, 'receipt.png', 'image/png', null, true), 12, 34);
            self::assertSame('image/png', $stage['mime']);
            self::assertSame(hash_file('sha256', $input), $stage['file_digest']);
            self::assertFileExists(Storage::disk('local')->path($stage['storage_path']));
            self::assertFileExists(Storage::disk('local')->path('receipt-staging/manifests/'.$stage['id'].'.json'));
            Carbon::setTestNow('2026-12-02 23:59:59');
            self::assertSame($stage['id'], $store->assertAttachable($stage['id'], 12, 34)['id']);
            self::assertSame('ready', $store->describe($stage['id'], false)['state']);
            try {
                $store->assertAttachable($stage['id'], 13, 34);
                self::fail('The staged object must not cross scopes.');
            } catch (RuntimeException) {
                self::assertFileExists(Storage::disk('local')->path($stage['storage_path']));
            }
            Carbon::setTestNow('2026-12-03 00:00:00');
            self::assertSame('expired', $store->describe($stage['id'], false)['state']);
            self::assertSame('linked', $store->describe($stage['id'], true)['state']);
            try {
                $store->assertAttachable($stage['id'], 12, 34);
                self::fail('The staged object must expire at the exact boundary.');
            } catch (RuntimeException) {
                self::assertFileExists(Storage::disk('local')->path($stage['storage_path']));
            }
        } finally {
            Carbon::setTestNow();
        }
    }
}
