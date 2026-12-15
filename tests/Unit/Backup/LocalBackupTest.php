<?php

namespace Tests\Unit\Backup;

use App\Services\Backup\LocalBackup;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SQLite3;

class LocalBackupTest extends TestCase
{
    private function fixture(bool $badCsv = false, bool $missingReceipt = false): array
    {
        $root = dirname(__DIR__, 3).'/.local-work/b10-backup-tests/'.bin2hex(random_bytes(12));
        mkdir($root.'/private/receipt-staging/objects', 0700, true);
        mkdir($root.'/private/receipt-staging/manifests', 0700, true);
        mkdir($root.'/private/import-batches', 0700, true);
        $id = '12345678-1234-4234-8234-123456789abc';
        $path = 'receipt-staging/objects/'.$id.'.bin';
        $receipt = 'receipt content';
        $csv = "name,amount\nexample,10\n";
        $meta = ['id' => $id, 'finance_scope_id' => 1, 'transaction_id' => 2, 'storage_path' => $path,
            'file_digest' => hash('sha256', $receipt), 'file_size' => strlen($receipt), 'mime' => 'application/pdf',
            'original_name' => 'receipt.pdf', 'expires_at' => '2099-01-01T00:00:00+00:00'];
        if (! $missingReceipt) {
            file_put_contents($root.'/private/'.$path, $receipt);
        }
        file_put_contents($root.'/private/receipt-staging/manifests/'.$id.'.json', json_encode($meta, JSON_THROW_ON_ERROR));
        file_put_contents($root.'/private/import-batches/'.$id.'.csv', $badCsv ? 'corrupt' : $csv);
        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE transactions (id INTEGER, finance_scope_id INTEGER, receipt_path TEXT)');
        $db->exec('CREATE TABLE receipt_objects (id TEXT, finance_scope_id INTEGER, transaction_id INTEGER, storage_path TEXT, file_digest TEXT, file_size INTEGER, mime TEXT, original_name TEXT)');
        $db->exec('CREATE TABLE transaction_import_batches (id TEXT, storage_path TEXT, file_digest TEXT)');
        $insert = $db->prepare('INSERT INTO receipt_objects VALUES (:id,1,2,:path,:digest,:size,:mime,:name)');
        foreach (['id' => $id, 'path' => $path, 'digest' => $meta['file_digest'], 'size' => strlen($receipt), 'mime' => 'application/pdf', 'name' => 'receipt.pdf'] as $key => $value) {
            $insert->bindValue(':'.$key, $value);
        }
        $insert->execute();
        $insert = $db->prepare('INSERT INTO transactions VALUES (2,1,:path)');
        $insert->bindValue(':path', $path);
        $insert->execute();
        $insert = $db->prepare('INSERT INTO transaction_import_batches VALUES (:id,:path,:digest)');
        $insert->bindValue(':id', $id);
        $insert->bindValue(':path', 'import-batches/'.$id.'.csv');
        $insert->bindValue(':digest', hash('sha256', $csv));
        $insert->execute();

        return [$root, $db, $id, $meta];
    }

    public function test_snapshot_contains_verified_receipt_and_import_files(): void
    {
        self::assertTrue(class_exists(LocalBackup::class), 'A safe local backup service must be available.');
        [$root, $db, $id, $meta] = $this->fixture();
        (new LocalBackup)->create($db, $root.'/private', $root.'/backup');
        (new LocalBackup)->verify($root.'/backup');

        self::assertFileExists($root.'/backup/complete.json');
        self::assertSame($meta['file_digest'], hash_file('sha256', $root.'/backup/private/'.$meta['storage_path']));
        self::assertFileExists($root.'/backup/private/receipt-staging/manifests/'.$id.'.json');
        self::assertFileExists($root.'/backup/private/import-batches/'.$id.'.csv');
        $restored = new SQLite3($root.'/backup/database.sqlite', SQLITE3_OPEN_READONLY);
        self::assertSame('ok', $restored->querySingle('PRAGMA integrity_check'));
        self::assertSame(1, $restored->querySingle('SELECT count(*) FROM receipt_objects'));
    }

    public function test_corrupt_import_is_not_marked_as_complete(): void
    {
        [$root, $db] = $this->fixture(true);
        try {
            (new LocalBackup)->create($db, $root.'/private', $root.'/backup');
            self::fail('Corrupt referenced files must fail backup.');
        } catch (RuntimeException) {
            self::assertFileDoesNotExist($root.'/backup/complete.json');
            self::assertFileExists($root.'/private/import-batches/12345678-1234-4234-8234-123456789abc.csv');
        }
    }

    public function test_retains_unlinked_staging_evidence(): void
    {
        [$root, $db] = $this->fixture();
        $path = 'receipt-staging/objects/orphan.bin';
        file_put_contents($root.'/private/'.$path, 'unlinked evidence');
        (new LocalBackup)->create($db, $root.'/private', $root.'/backup');
        self::assertSame('unlinked evidence', file_get_contents($root.'/backup/private/'.$path));
    }

    public function test_incomplete_backup_cannot_be_verified(): void
    {
        [$root] = $this->fixture();
        mkdir($root.'/incomplete');
        $this->expectException(RuntimeException::class);
        (new LocalBackup)->verify($root.'/incomplete');
    }

    public function test_existing_destination_is_never_overwritten(): void
    {
        [$root, $db] = $this->fixture();
        mkdir($root.'/backup');
        file_put_contents($root.'/backup/sentinel', 'preserve');
        try {
            (new LocalBackup)->create($db, $root.'/private', $root.'/backup');
            self::fail('Existing destination must be refused.');
        } catch (RuntimeException) {
            self::assertSame('preserve', file_get_contents($root.'/backup/sentinel'));
        }
    }

    public function test_missing_referenced_receipt_cannot_be_marked_complete(): void
    {
        [$root, $db] = $this->fixture(false, true);
        try {
            (new LocalBackup)->create($db, $root.'/private', $root.'/backup');
            self::fail('A missing receipt must fail backup.');
        } catch (RuntimeException) {
            self::assertFileDoesNotExist($root.'/backup/complete.json');
        }
    }

    public function test_unregistered_transaction_receipt_is_rejected(): void
    {
        [$root, $db] = $this->fixture();
        $db->exec("INSERT INTO transactions VALUES (3,1,'unregistered.bin')");
        try {
            (new LocalBackup)->create($db, $root.'/private', $root.'/backup');
            self::fail('An unregistered receipt must fail backup.');
        } catch (RuntimeException) {
            self::assertFileDoesNotExist($root.'/backup/complete.json');
        }
    }

    public function test_verification_rejects_invalid_database_hash(): void
    {
        [$root] = $this->fixture();
        mkdir($root.'/bad-backup');
        file_put_contents($root.'/bad-backup/database.sqlite', 'bad database');
        file_put_contents($root.'/bad-backup/complete.json', json_encode([
            'version' => 1, 'database_sha256' => str_repeat('0', 64), 'private_files' => [],
        ], JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        (new LocalBackup)->verify($root.'/bad-backup');
    }
}
