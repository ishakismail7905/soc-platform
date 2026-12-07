<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Throwable;

/** Proves a backup works, or recovers into a new empty database. It never overwrites data. */
class RestoreBackup extends Command
{
    protected $signature = 'soc:restore
        {backup : the backup\'s name, such as 20261208-020000}
        {--from= : the database the backup was made of; default is the current one}
        {--into= : a database with no tables, for a real recovery; default is the scratch database}
        {--keep : keep the scratch database after the check}
        {--files-to= : an empty folder to unpack the private files into; default is a temporary one}';

    protected $description = 'Restore a backup into a scratch (or empty) database and check rows, audit chain and files';

    public function handle(BackupService $backups): int
    {
        try {
            $result = $backups->restore($this->argument('backup'), $this->option('into'), $this->option('keep'), $this->option('files-to'), $this->option('from'));
        } catch (Throwable $e) {
            report($e);
            $this->error('Restore failed: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info("Restore check passed: every table complete, {$result['entries']} activity-log entries verified, "
            ."{$result['anchors']} anchors matched, {$result['files']} evidence and report files match their hashes.");

        return self::SUCCESS;
    }
}
