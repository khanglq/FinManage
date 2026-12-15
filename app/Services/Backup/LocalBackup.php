<?php

namespace App\Services\Backup;

use RuntimeException;
use SQLite3;
use Throwable;

/** Captures one SQLite snapshot and the immutable private files referenced by it. */
final class LocalBackup
{
    public function verify(string $directory): void
    {
        $root = realpath($directory);
        if ($root === false || ! is_dir($root) || ! is_file($root.'/complete.json')) {
            throw new RuntimeException('Backup is incomplete or inaccessible.');
        }
        try {
            $manifest = json_decode((string) file_get_contents($root.'/complete.json'), true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new RuntimeException('Invalid backup completion manifest.', 0, $e);
        }
        if (! is_array($manifest) || ($manifest['version'] ?? null) !== 1 || ! is_array($manifest['private_files'] ?? null)
            || ! is_string($manifest['database_sha256'] ?? null) || ! is_file($root.'/database.sqlite')
            || ! hash_equals($manifest['database_sha256'], (string) hash_file('sha256', $root.'/database.sqlite'))) {
            throw new RuntimeException('Backup database or completion manifest is invalid.');
        }
        foreach ($manifest['private_files'] as $path => $hash) {
            if (! is_string($path) || ! preg_match('~^(?:receipt-staging/(?:objects|manifests)|import-batches)/[a-zA-Z0-9._-]+$~D', $path)
                || ! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                throw new RuntimeException('Invalid private file entry in completion manifest.');
            }
            $file = $this->sourceFile($root.'/private', $path);
            if (! hash_equals($hash, (string) hash_file('sha256', $file))) {
                throw new RuntimeException('Backup private file hash mismatch: '.$path);
            }
        }
        $db = new SQLite3($root.'/database.sqlite', SQLITE3_OPEN_READONLY);
        try {
            if ($db->querySingle('PRAGMA integrity_check') !== 'ok'
                || $db->query('PRAGMA foreign_key_check')->fetchArray(SQLITE3_ASSOC) !== false
                || $db->querySingle('SELECT count(*) FROM transactions t LEFT JOIN receipt_objects r ON r.transaction_id=t.id AND r.finance_scope_id=t.finance_scope_id AND r.storage_path=t.receipt_path WHERE t.receipt_path IS NOT NULL AND r.id IS NULL') !== 0) {
                throw new RuntimeException('Backup database integrity or receipt references are invalid.');
            }
            $rows = $db->query('SELECT id, storage_path, file_digest FROM receipt_objects');
            while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                $id = $this->uuid($row['id']);
                if ($row['storage_path'] !== 'receipt-staging/objects/'.$id.'.bin'
                    || ($manifest['private_files'][$row['storage_path']] ?? null) !== $row['file_digest']
                    || ! isset($manifest['private_files']['receipt-staging/manifests/'.$id.'.json'])) {
                    throw new RuntimeException('Backup is missing a referenced receipt.');
                }
            }
            $rows = $db->query('SELECT id, storage_path, file_digest FROM transaction_import_batches');
            while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                if ($row['storage_path'] !== 'import-batches/'.$this->uuid($row['id']).'.csv'
                    || ($manifest['private_files'][$row['storage_path']] ?? null) !== $row['file_digest']) {
                    throw new RuntimeException('Backup is missing a referenced import file.');
                }
            }
        } finally {
            $db->close();
        }
    }

    public function create(SQLite3 $source, string $storageRoot, string $destination): void
    {
        $storage = realpath($storageRoot);
        $parent = realpath(dirname($destination));
        $name = basename($destination);
        if ($storage === false || $parent === false || ! is_dir($storage) || ! is_dir($parent)
            || $name === '.' || $name === '..' || $name === '' || file_exists($destination)
            || $this->isWithin($parent, $storage)) {
            throw new RuntimeException('Invalid storage or backup destination; the destination must be new and outside private storage.');
        }
        $destination = $parent.DIRECTORY_SEPARATOR.$name;
        if (! @mkdir($destination, 0700)) {
            throw new RuntimeException('Unable to create a new backup directory.');
        }

        $target = new SQLite3($destination.'/database.sqlite', SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        try {
            $target->exec('PRAGMA journal_mode=PERSIST');
            if (! $source->backup($target)) {
                throw new RuntimeException('Unable to capture the SQLite snapshot.');
            }
        } finally {
            $target->close();
        }
        $databaseFile = @fopen($destination.'/database.sqlite', 'r+b');
        if (! is_resource($databaseFile)) {
            throw new RuntimeException('Unable to open SQLite snapshot for synchronization.');
        }
        try {
            if (! fflush($databaseFile) || (function_exists('fsync') && ! fsync($databaseFile))) {
                throw new RuntimeException('Unable to synchronize SQLite snapshot.');
            }
        } finally {
            fclose($databaseFile);
        }

        $files = (new PrivateFileLock)->run($storage, LOCK_EX, function () use ($destination, $storage): array {
            $snapshot = new SQLite3($destination.'/database.sqlite', SQLITE3_OPEN_READONLY);
            try {
                if ($snapshot->querySingle('PRAGMA integrity_check') !== 'ok'
                    || $snapshot->query('PRAGMA foreign_key_check')->fetchArray(SQLITE3_ASSOC) !== false) {
                    throw new RuntimeException('SQLite snapshot integrity check failed.');
                }
                $missing = $snapshot->querySingle('SELECT count(*) FROM transactions t LEFT JOIN receipt_objects r ON r.transaction_id=t.id AND r.finance_scope_id=t.finance_scope_id AND r.storage_path=t.receipt_path WHERE t.receipt_path IS NOT NULL AND r.id IS NULL');
                if ($missing !== 0) {
                    throw new RuntimeException('A transaction references an unregistered receipt.');
                }
                $files = [];
                $rows = $snapshot->query('SELECT id, finance_scope_id, transaction_id, storage_path, file_digest, file_size, mime, original_name FROM receipt_objects');
                while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                    $id = $this->uuid($row['id']);
                    $objectPath = 'receipt-staging/objects/'.$id.'.bin';
                    $manifestPath = 'receipt-staging/manifests/'.$id.'.json';
                    if ($row['storage_path'] !== $objectPath) {
                        throw new RuntimeException('Invalid receipt object path.');
                    }
                    $manifestSource = $this->sourceFile($storage, $manifestPath);
                    try {
                        $manifestBytes = file_get_contents($manifestSource);
                        if (! is_string($manifestBytes)) {
                            throw new RuntimeException('Unable to read receipt manifest.');
                        }
                        $manifest = json_decode($manifestBytes, true, 32, JSON_THROW_ON_ERROR);
                    } catch (Throwable $e) {
                        throw new RuntimeException('Invalid receipt manifest.', 0, $e);
                    }
                    foreach (['id', 'finance_scope_id', 'transaction_id', 'storage_path', 'file_digest', 'file_size', 'mime', 'original_name'] as $field) {
                        if (! is_array($manifest) || ! array_key_exists($field, $manifest) || (string) $manifest[$field] !== (string) $row[$field]) {
                            throw new RuntimeException('Receipt manifest does not match the database snapshot.');
                        }
                    }
                    try {
                        if (! is_string($manifest['expires_at'] ?? null)) {
                            throw new RuntimeException('Missing receipt expiry.');
                        }
                        new \DateTimeImmutable($manifest['expires_at']);
                    } catch (Throwable $e) {
                        throw new RuntimeException('Invalid receipt expiry.', 0, $e);
                    }
                    $files[$objectPath] = $this->copyVerified($storage, $destination, $objectPath, $row['file_digest'], (int) $row['file_size']);
                    $manifestDigest = hash('sha256', $manifestBytes);
                    $files[$manifestPath] = $this->copyVerified($storage, $destination, $manifestPath, $manifestDigest);
                }
                $rows = $snapshot->query('SELECT id, storage_path, file_digest FROM transaction_import_batches');
                while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                    $path = 'import-batches/'.$this->uuid($row['id']).'.csv';
                    if ($row['storage_path'] !== $path) {
                        throw new RuntimeException('Invalid import batch path.');
                    }
                    $files[$path] = $this->copyVerified($storage, $destination, $path, $row['file_digest']);
                }
            } finally {
                $snapshot->close();
            }

            // Also preserve unlinked, expired and partially staged evidence from B05.
            foreach (['receipt-staging/objects', 'receipt-staging/manifests', 'import-batches'] as $directory) {
                $sourceDir = $storage.'/'.$directory;
                if (! is_dir($sourceDir)) {
                    continue;
                }
                $resolved = realpath($sourceDir);
                if ($resolved === false || ! $this->isWithin($resolved, $storage)) {
                    throw new RuntimeException('Private staging directory is outside storage.');
                }
                foreach (new \DirectoryIterator($sourceDir) as $entry) {
                    if ($entry->isDot()) {
                        continue;
                    }
                    if (! $entry->isFile() || $entry->isLink()) {
                        throw new RuntimeException('Unexpected item in private staging directory.');
                    }
                    $path = $directory.'/'.$entry->getFilename();
                    if (isset($files[$path])) {
                        continue;
                    }
                    $digest = hash_file('sha256', $this->sourceFile($storage, $path));
                    if (! is_string($digest)) {
                        throw new RuntimeException('Unable to hash private staging evidence.');
                    }
                    $files[$path] = $this->copyVerified($storage, $destination, $path, $digest);
                }
            }

            return $files;
        });

        $databaseHash = hash_file('sha256', $destination.'/database.sqlite');
        if (! is_string($databaseHash)) {
            throw new RuntimeException('Unable to hash database snapshot.');
        }
        $this->writeExclusive($destination.'/complete.json', json_encode([
            'version' => 1, 'database_sha256' => $databaseHash, 'private_files' => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function uuid(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $value)) {
            throw new RuntimeException('Invalid object identifier in database snapshot.');
        }

        return $value;
    }

    private function sourceFile(string $root, string $path): string
    {
        $file = realpath($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path));
        if ($file === false || ! is_file($file) || ! $this->isWithin($file, $root)) {
            throw new RuntimeException('A referenced private file is missing or outside private storage: '.$path);
        }

        return $file;
    }

    private function isWithin(string $path, string $root): bool
    {
        $path = strtolower(str_replace('\\', '/', rtrim($path, '/\\')));
        $root = strtolower(str_replace('\\', '/', rtrim($root, '/\\')));

        return $path === $root || str_starts_with($path, $root.'/');
    }

    private function copyVerified(string $root, string $destination, string $path, mixed $expected, ?int $size = null): string
    {
        if (! is_string($expected) || ! preg_match('/^[a-f0-9]{64}$/D', $expected)) {
            throw new RuntimeException('Invalid expected file hash: '.$path);
        }
        $source = $this->sourceFile($root, $path);
        $target = $destination.'/private/'.$path;
        if (! is_dir(dirname($target)) && ! @mkdir(dirname($target), 0700, true) && ! is_dir(dirname($target))) {
            throw new RuntimeException('Unable to create backup file directory.');
        }
        $in = @fopen($source, 'rb');
        $out = @fopen($target, 'xb');
        if (! is_resource($in) || ! is_resource($out)) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            throw new RuntimeException('Unable to copy a private file: '.$path);
        }
        try {
            $bytes = stream_copy_to_stream($in, $out);
            if ($bytes === false || ($size !== null && $bytes !== $size) || ! fflush($out)
                || (function_exists('fsync') && ! fsync($out))) {
                throw new RuntimeException('Unable to persist a private file: '.$path);
            }
        } finally {
            fclose($in);
            fclose($out);
        }
        $actual = hash_file('sha256', $target);
        if (! is_string($actual) || ! hash_equals($expected, $actual)) {
            throw new RuntimeException('Private file hash does not match the database snapshot: '.$path);
        }

        return $actual;
    }

    private function writeExclusive(string $path, string $data): void
    {
        $file = @fopen($path, 'xb');
        if (! is_resource($file)) {
            throw new RuntimeException('Unable to create backup completion manifest.');
        }
        try {
            if (fwrite($file, $data) !== strlen($data) || ! fflush($file)
                || (function_exists('fsync') && ! fsync($file))) {
                throw new RuntimeException('Unable to persist backup completion manifest.');
            }
        } finally {
            fclose($file);
        }
    }
}
