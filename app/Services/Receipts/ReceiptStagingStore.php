<?php

namespace App\Services\Receipts;

use App\Services\Backup\PrivateFileLock;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Private, exclusive objects and manifests are retained for reconciliation, including failures. */
final class ReceiptStagingStore
{
    public function __construct(private readonly ReceiptStagePolicy $policy) {}

    /** @return array<string, int|string> */
    public function stage(UploadedFile $file, int $scopeId, int $transactionId): array
    {
        if ($scopeId < 1 || $transactionId < 1 || config('filesystems.disks.local.driver') !== 'local') {
            throw new RuntimeException('Invalid receipt staging scope, transaction or storage.');
        }
        $retention = $this->positiveSetting('finmanage.import_csv.staging_retention_hours');
        $preview = $this->positiveSetting('finmanage.import_csv.preview_ttl_hours');
        $created = DateTimeImmutable::createFromInterface(now());
        $expires = $this->policy->expiresAt($created, $retention, $preview);
        $source = $file->getRealPath();
        $size = $file->getSize();
        $digest = is_string($source) ? hash_file('sha256', $source) : false;
        $mime = $file->getMimeType();
        $limit = $this->positiveSetting('finmanage.receipts.max_file_kib') * 1024;
        if (! is_string($source) || ! is_string($digest) || ! is_int($size) || $size < 1 || $size > $limit
            || ! is_string($mime) || ! in_array($mime, (array) config('finmanage.receipts.allowed_types'), true)) {
            throw new RuntimeException('Unable to stage receipt source.');
        }
        $id = (string) Str::uuid();
        $stage = [
            'id' => $id, 'finance_scope_id' => $scopeId, 'transaction_id' => $transactionId,
            'storage_path' => 'receipt-staging/objects/'.$id.'.bin', 'file_digest' => $digest, 'file_size' => $size,
            'mime' => $mime,
            'original_name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
            'created_at' => $created->format(DATE_ATOM), 'expires_at' => $expires->format(DATE_ATOM),
        ];
        $disk = Storage::disk('local');
        return app(PrivateFileLock::class)->run($disk->path(''), LOCK_SH, function () use ($disk, $stage, $source, $size, $id, $scopeId, $transactionId): array {
            $manifest = $disk->path('receipt-staging/manifests/'.$id.'.json');
            $target = $disk->path($stage['storage_path']);
            File::ensureDirectoryExists(dirname($manifest));
            File::ensureDirectoryExists(dirname($target));
            $this->writeExclusive($manifest, json_encode($stage, JSON_THROW_ON_ERROR));
            $sourceStream = @fopen($source, 'rb');
            $output = @fopen($target, 'xb');
            if (! is_resource($sourceStream) || ! is_resource($output)) {
                if (is_resource($sourceStream)) {
                    fclose($sourceStream);
                }
                if (is_resource($output)) {
                    fclose($output);
                }
                throw new RuntimeException('Unable to open receipt staging object.');
            }
            try {
                if (stream_copy_to_stream($sourceStream, $output) !== $size || ! fflush($output)
                    || (function_exists('fsync') && ! fsync($output))) {
                    throw new RuntimeException('Unable to write receipt staging object.');
                }
            } finally {
                fclose($sourceStream);
                fclose($output);
            }

            return $this->assertAttachable($id, $scopeId, $transactionId);
        });
    }

    /** @return array<string, int|string> */
    public function assertAttachable(string $id, int $scopeId, int $transactionId): array
    {
        $stage = $this->describe($id, false);
        if ($stage['state'] !== 'ready' || $stage['finance_scope_id'] !== $scopeId || $stage['transaction_id'] !== $transactionId) {
            throw new RuntimeException('Staged receipt is invalid, out of scope or expired.');
        }

        unset($stage['state']);

        return $stage;
    }

    /** @return array<string, int|string> */
    public function describe(string $id, bool $linked): array
    {
        try {
            $stage = $this->loadManifest($id);
            $path = Storage::disk('local')->path($stage['storage_path']);
            if (! is_file($path)) {
                $state = 'missing';
            } elseif (filesize($path) !== $stage['file_size'] || ! hash_equals($stage['file_digest'], (string) hash_file('sha256', $path))) {
                $state = 'corrupt';
            } else {
                $state = $this->policy->state($linked, new DateTimeImmutable($stage['expires_at']), now());
            }

            return [...$stage, 'state' => $state];
        } catch (\Throwable) {
            return ['id' => $id, 'state' => 'invalid'];
        }
    }

    /** @return array<string, int|string> */
    private function loadManifest(string $id): array
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Invalid staged receipt identifier.');
        }
        $manifest = Storage::disk('local')->get('receipt-staging/manifests/'.$id.'.json');
        try {
            $stage = is_string($manifest) ? json_decode($manifest, true, 32, JSON_THROW_ON_ERROR) : null;
            $expires = is_array($stage) && is_string($stage['expires_at'] ?? null) ? new DateTimeImmutable($stage['expires_at']) : null;
        } catch (\Throwable) {
            throw new RuntimeException('Invalid staged receipt manifest.');
        }
        if (! is_array($stage) || ($stage['id'] ?? null) !== $id || ! is_int($stage['finance_scope_id'] ?? null)
            || ! is_int($stage['transaction_id'] ?? null) || ($stage['storage_path'] ?? null) !== 'receipt-staging/objects/'.$id.'.bin'
            || ! is_int($stage['file_size'] ?? null) || $stage['file_size'] < 1 || ! is_string($stage['file_digest'] ?? null)
            || ! preg_match('/^[a-f0-9]{64}$/D', $stage['file_digest']) || ! is_string($stage['mime'] ?? null)
            || ! is_string($stage['original_name'] ?? null) || ! $expires) {
            throw new RuntimeException('Invalid staged receipt manifest.');
        }

        return $stage;
    }

    private function writeExclusive(string $path, string $contents): void
    {
        $stream = @fopen($path, 'xb');
        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to create receipt manifest.');
        }
        try {
            if (fwrite($stream, $contents) !== strlen($contents) || ! fflush($stream)
                || (function_exists('fsync') && ! fsync($stream))) {
                throw new RuntimeException('Unable to write receipt manifest.');
            }
        } finally {
            fclose($stream);
        }
    }

    private function positiveSetting(string $key): int
    {
        $value = config($key);
        if ((! is_int($value) && ! is_string($value)) || filter_var($value, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 87600]]) === false) {
            throw new RuntimeException('Invalid receipt staging setting: '.$key);
        }

        return (int) $value;
    }
}
