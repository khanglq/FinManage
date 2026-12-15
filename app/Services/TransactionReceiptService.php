<?php

namespace App\Services;

use App\Models\Transaction;
use App\Services\Receipts\ReceiptStagingFeature;
use App\Services\Receipts\ReceiptStagingStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TransactionReceiptService
{
    public function store(Transaction $transaction, ?UploadedFile $receipt): Transaction
    {
        if (! $receipt instanceof UploadedFile) {
            return $transaction;
        }

        $originalName = $receipt->getClientOriginalName();
        $mime = $receipt->getMimeType() ?: $receipt->getClientMimeType();
        $size = $receipt->getSize();
        $source = $receipt->getRealPath();
        $sourceHash = is_string($source) ? hash_file('sha256', $source) : false;
        if (! is_string($sourceHash)) {
            throw new \RuntimeException('Unable to verify transaction receipt.');
        }
        abort_unless(app(ReceiptStagingFeature::class)->enabled((int) $transaction->finance_scope_id), 404);
        app(ReceiptStagingFeature::class)->assertAvailable();

        return $this->storeStaged($transaction, $receipt, $sourceHash, $originalName, $mime, $size);
    }

    private function storeStaged(Transaction $transaction, UploadedFile $receipt, string $sourceHash, string $name, ?string $mime, int $size): Transaction
    {
        return DB::transaction(function () use ($transaction, $receipt, $sourceHash, $name, $mime, $size): Transaction {
            $current = Transaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $current->finance_scope_id === (int) $transaction->finance_scope_id, 409);
            $disk = Storage::disk('local');
            $path = $current->receipt_path;
            $registered = $path && str_starts_with($path, 'receipt-staging/objects/')
                && DB::table('receipt_objects')->where('transaction_id', $current->id)->where('storage_path', $path)
                    ->where('finance_scope_id', $current->finance_scope_id)->where('file_digest', $sourceHash)->exists();
            if ($path && $registered && $current->receipt_original_name === $name && $current->receipt_mime === $mime
                && $current->receipt_size === $size && $disk->exists($path) && $disk->size($path) === $size
                && $this->streamMatches($disk->readStream($path), $sourceHash)) {
                return $current;
            }
            $store = app(ReceiptStagingStore::class);
            $stage = $store->stage($receipt, (int) $current->finance_scope_id, (int) $current->id);
            $stage = $store->assertAttachable($stage['id'], (int) $current->finance_scope_id, (int) $current->id);
            $current->forceFill([
                'receipt_path' => $stage['storage_path'], 'receipt_original_name' => $stage['original_name'],
                'receipt_mime' => $stage['mime'], 'receipt_size' => $stage['file_size'],
            ])->save();
            DB::table('receipt_objects')->insert([
                'id' => $stage['id'], 'finance_scope_id' => $current->finance_scope_id, 'transaction_id' => $current->id,
                'storage_path' => $stage['storage_path'], 'file_digest' => $stage['file_digest'], 'file_size' => $stage['file_size'],
                'mime' => $stage['mime'], 'original_name' => $stage['original_name'],
                'expires_at' => Carbon::parse($stage['expires_at']), 'linked_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $current->refresh();
        });
    }

    private function streamMatches(mixed $stream, string $sourceHash): bool
    {
        if (! is_resource($stream)) {
            return false;
        }
        try {
            $hash = hash_init('sha256');

            return hash_update_stream($hash, $stream) !== false && hash_equals($sourceHash, hash_final($hash));
        } finally {
            fclose($stream);
        }
    }

    public function delete(Transaction $transaction): Transaction
    {
        abort_unless(app(ReceiptStagingFeature::class)->enabled((int) $transaction->finance_scope_id), 404);
        app(ReceiptStagingFeature::class)->assertAvailable();

        return DB::transaction(function () use ($transaction): Transaction {
            $current = Transaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $current->finance_scope_id === (int) $transaction->finance_scope_id
                && $current->receipt_path === $transaction->receipt_path, 409);
            $transaction = $current;
            $transaction->forceFill([
                'receipt_path' => null,
                'receipt_original_name' => null,
                'receipt_mime' => null,
                'receipt_size' => null,
            ])->save();

            return $transaction->refresh();
        });
    }

    /** Resolve a registered staged receipt only within private storage. */
    public function resolvePath(string $storedPath, ?Transaction $transaction = null): ?string
    {
        $path = ltrim(str_replace('\\', '/', $storedPath), '/');
        if ($path === '' || str_contains($path, "\0")) {
            return null;
        }
        $parts = explode('/', $path);
        if (in_array('..', $parts, true) || in_array('.', $parts, true)) {
            return null;
        }

        if (! str_starts_with($path, 'receipt-staging/objects/') || ! $transaction || $transaction->receipt_path !== $storedPath) {
            return null;
        }
        app(ReceiptStagingFeature::class)->assertAvailable();
        $object = DB::table('receipt_objects')->where('storage_path', $path)
            ->where('transaction_id', $transaction->id)->where('finance_scope_id', $transaction->finance_scope_id)->first();
        if (! $object) {
            return null;
        }
        $base = realpath(Storage::disk('local')->path(''));
        if ($base === false) {
            return null;
        }
        $file = realpath($base.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path));
        if ($file === false || ! is_file($file)) {
            return null;
        }
        $prefix = rtrim($base, '/\\').DIRECTORY_SEPARATOR;
        $within = DIRECTORY_SEPARATOR === '\\'
            ? str_starts_with(strtolower($file), strtolower($prefix))
            : str_starts_with($file, $prefix);

        if (! $within) {
            return null;
        }
        if (filesize($file) !== (int) $object->file_size
            || ! hash_equals($object->file_digest, (string) hash_file('sha256', $file))) {
            return null;
        }

        return $file;
    }
}
