<?php

namespace App\Console\Commands;

use App\Services\Backup\LocalBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use SQLite3;
use Throwable;

class BackupLocal extends Command
{
    protected $signature = 'finmanage:backup-local {destination : New absolute directory for the backup}';

    protected $description = 'Capture and verify an online SQLite and private staging backup';

    public function handle(LocalBackup $backup): int
    {
        $destination = (string) $this->argument('destination');
        try {
            if (! preg_match('~^(?:[a-zA-Z]:[\\\\/]|/)~', $destination)
                || DB::getDriverName() !== 'sqlite' || config('filesystems.disks.local.driver') !== 'local') {
                throw new \RuntimeException('Backup requires an absolute destination, SQLite and local private storage.');
            }
            $database = realpath((string) DB::connection()->getDatabaseName());
            $parent = realpath(dirname($destination));
            if ($database === false || $parent === false || ! is_file($database)) {
                throw new \RuntimeException('Database or destination parent does not exist.');
            }
            foreach ([public_path(), storage_path('app/public')] as $webPath) {
                $public = realpath($webPath);
                $normalized = strtolower(str_replace('\\', '/', $parent));
                $blocked = $public === false ? null : strtolower(str_replace('\\', '/', rtrim($public, '/\\')));
                if ($blocked !== null && ($normalized === $blocked || str_starts_with($normalized, $blocked.'/'))) {
                    throw new \RuntimeException('Backup destination must not be in a public directory.');
                }
            }
            $storage = Storage::disk('local')->path('');
            if (! is_dir($storage) && ! @mkdir($storage, 0700, true) && ! is_dir($storage)) {
                throw new \RuntimeException('Unable to create private storage directory.');
            }
            $source = new SQLite3($database, SQLITE3_OPEN_READONLY);
            $source->busyTimeout(10000);
            try {
                $backup->create($source, $storage, $destination);
            } finally {
                $source->close();
            }
            $backup->verify($destination);
            $this->info('Backup created and verified: '.$destination);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Backup failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
