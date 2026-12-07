<?php

namespace App\Console\Commands;

use App\Services\ActivityLogger;
use App\Services\AuditChain;
use App\Support\AuditEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Hourly (D-4): write the newest activity-log id and hash outside the database. See AuditChain. */
class AnchorAuditLog extends Command
{
    protected $signature = 'soc:audit-anchor
        {--reset : start again after the database was rebuilt or restored on purpose; old anchors are set aside}
        {--reason= : why, required with --reset}';

    protected $description = 'Write the latest activity-log hash to the anchor file and the application log';

    public function handle(AuditChain $chain, ActivityLogger $logger): int
    {
        $db = DB::connection();
        $database = $db->getDatabaseName();
        $reason = trim((string) $this->option('reason'));

        if ($this->option('reset')) {
            if (mb_strlen($reason) < 5) {
                $this->error('--reset needs --reason="..." (at least 5 characters). It is written to the activity log.');

                return self::FAILURE;
            }
            $chain->retireAnchors($database);
        } elseif (($problem = $chain->checkAnchors($db, $database)['problem']) !== null) {
            // Anchoring a damaged log would make the damage look approved.
            Log::critical('Activity log does not match its anchors', ['problem' => $problem]);
            $this->error("{$problem}. No new anchor was written.");

            return self::FAILURE;
        } elseif (($last = $chain->latestAnchor($database)) !== null && $last['id'] === (int) $db->table('activity_logs')->max('id')) {
            $this->info('Nothing new since the last anchor.');

            return self::SUCCESS;
        }

        $entry = $logger->log(AuditEvent::AUDIT_ANCHORED, null, $this->option('reset') ? ['reset_reason' => $reason] : []);
        if (! $chain->writeAnchor($database, $entry->id, $entry->hash)) {
            Log::critical('The audit anchor file could not be written');
            $this->error('The anchor file could not be written.');

            return self::FAILURE;
        }
        Log::notice('Activity log anchored', ['id' => $entry->id, 'hash' => $entry->hash]);
        $this->info("Anchored entry id {$entry->id}: {$entry->hash}");

        return self::SUCCESS;
    }
}
