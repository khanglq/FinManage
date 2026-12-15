<?php

use App\Services\Backup\PrivateFileLock;
use App\Services\Import\PreviewImport;
use App\Services\Receipts\ReceiptStagingStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

[$script, $mode, $root] = $argv;
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['filesystems.disks.local.root' => $root.'/private', 'finmanage.receipts.allowed_types' => ['image/png'],
    'finmanage.import_csv.preview_ttl_hours' => 24, 'finmanage.import_csv.staging_retention_hours' => 48]);
Storage::forgetDisk('local');

if ($mode === 'hold') {
    app(PrivateFileLock::class)->run($root.'/private', LOCK_EX, function () use ($root): void {
        file_put_contents($root.'/hold.ready', 'ready');
        $deadline = microtime(true) + 20;
        while (! is_file($root.'/hold.release')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Lock test timed out.');
            }
            usleep(20000);
            clearstatcache();
        }
    });
} elseif ($mode === 'receipt') {
    file_put_contents($root.'/receipt.started', 'started');
    $file = new UploadedFile($root.'/input.png', 'receipt.png', 'image/png', null, true);
    app(ReceiptStagingStore::class)->stage($file, 1, 2);
    file_put_contents($root.'/receipt.done', 'done');
} elseif ($mode === 'csv') {
    file_put_contents($root.'/csv.started', 'started');
    $method = new ReflectionMethod(PreviewImport::class, 'storeNewFile');
    $method->invoke(app(PreviewImport::class), 'import-batches/lock-test.csv', "name,amount\n");
    file_put_contents($root.'/csv.done', 'done');
} else {
    throw new RuntimeException('Unknown lock worker mode.');
}
