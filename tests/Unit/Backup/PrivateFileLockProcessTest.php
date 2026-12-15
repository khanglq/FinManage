<?php

namespace Tests\Unit\Backup;

use PHPUnit\Framework\TestCase;
use RuntimeException;

class PrivateFileLockProcessTest extends TestCase
{
    public function test_receipt_and_csv_writers_wait_for_backup_and_resume(): void
    {
        $root = dirname(__DIR__, 3).'/.local-work/b10-lock-tests/'.bin2hex(random_bytes(12));
        mkdir($root, 0700, true);
        file_put_contents($root.'/input.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aB9sAAAAASUVORK5CYII='));
        $processes = [];
        try {
            $processes[] = $this->start('hold', $root);
            $this->waitFor($root.'/hold.ready');
            $processes[] = $this->start('receipt', $root);
            $processes[] = $this->start('csv', $root);
            $this->waitFor($root.'/receipt.started');
            $this->waitFor($root.'/csv.started');
            usleep(300000);
            clearstatcache();
            self::assertFileDoesNotExist($root.'/receipt.done');
            self::assertFileDoesNotExist($root.'/csv.done');
            file_put_contents($root.'/hold.release', 'release');
            $this->waitFor($root.'/receipt.done');
            $this->waitFor($root.'/csv.done');
            self::assertFileExists($root.'/private/import-batches/lock-test.csv');
        } finally {
            if (! is_file($root.'/hold.release')) {
                file_put_contents($root.'/hold.release', 'release');
            }
            foreach ($processes as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
            }
        }
    }

    private function start(string $mode, string $root): array
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2).'/Support/BackupLockWorker.php', $mode, $root],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start lock test worker.');
        }

        return [$process, $pipes];
    }

    private function waitFor(string $path): void
    {
        $deadline = microtime(true) + 10;
        while (! is_file($path)) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Lock worker did not reach checkpoint: '.basename($path));
            }
            usleep(20000);
            clearstatcache();
        }
    }
}
