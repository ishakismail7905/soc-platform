<?php

namespace App\Console\Commands;

use App\Services\RetentionService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/** Daily (NFR-7). See docs/operations/retention-and-purge.md. */
class RunRetention extends Command
{
    protected $signature = 'soc:retention {--dry-run : only show what would happen}';

    protected $description = 'Archive and delete alerts past the online period, and delete archive files past the archive period';

    public function handle(RetentionService $retention): int
    {
        if ($this->option('dry-run')) {
            $alerts = $retention->expiredCount();
            $files = count($retention->expiredArchives());
            $this->info("{$alerts} ".Str::plural('alert', $alerts).' would be archived and deleted.');
            $this->info("{$files} archive ".Str::plural('file', $files).' would be deleted.');

            return self::SUCCESS;
        }

        try {
            $this->info("Alerts archived and deleted: {$retention->purgeAlerts()}");
            $this->info("Expired archive files deleted: {$retention->deleteExpiredArchives()}");
        } catch (Throwable $e) {
            report($e);
            $this->error('Retention stopped: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
