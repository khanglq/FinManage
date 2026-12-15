<?php

namespace App\Services\Backup;

use RuntimeException;

/** Coordinates application staging writes and online backup across PHP processes. */
final class PrivateFileLock
{
    public function run(string $root, int $mode, callable $operation): mixed
    {
        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Unable to create private storage.');
        }
        $lock = @fopen($root.'/.finmanage-file-write.lock', 'c+b');
        if (! is_resource($lock)) {
            throw new RuntimeException('Unable to open private storage lock.');
        }
        try {
            if (! flock($lock, $mode)) {
                throw new RuntimeException('Unable to acquire private storage lock.');
            }
            try {
                return $operation();
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }
}
