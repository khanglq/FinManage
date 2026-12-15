<?php

namespace App\Console\Commands;

use App\Services\Backup\LocalBackup;
use Illuminate\Console\Command;
use Throwable;

class VerifyLocalBackup extends Command
{
    protected $signature = 'finmanage:backup-local-verify {directory : Backup directory to verify}';

    protected $description = 'Verify the database and private files in a local backup';

    public function handle(LocalBackup $backup): int
    {
        try {
            $backup->verify((string) $this->argument('directory'));
            $this->info('Backup is complete and verified.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Backup verification failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
