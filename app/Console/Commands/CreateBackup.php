<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Throwable;

/** Nightly on staging (D-3), or by hand at any time. See docs/operations/backup-and-restore.md. */
class CreateBackup extends Command
{
    protected $signature = 'soc:backup';

    protected $description = 'Make an encrypted backup of the database and the private files, and keep the last 14';

    public function handle(BackupService $backups): int
    {
        try {
            $name = $backups->create();
        } catch (Throwable $e) {
            report($e);
            $this->error('No backup was made: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info("Backup {$name} made. Check it with: soc:restore {$name}");

        return self::SUCCESS;
    }
}
