<?php

namespace App\Console\Commands;

use App\Services\AuditChain;
use Illuminate\Console\Command;

class VerifyAuditChain extends Command
{
    protected $signature = 'soc:audit-verify';

    protected $description = 'Recompute the activity-log hash chain, compare it with the anchors and report the first problem';

    public function handle(AuditChain $chain): int
    {
        $result = $chain->check();
        if ($result['problem'] !== null) {
            $this->error($result['problem']);

            return self::FAILURE;
        }

        $this->info("OK: {$result['entries']} entries verified");
        $this->line($result['anchors'] === 0 ? 'No anchors yet (soc:audit-anchor writes one).' : "Anchors matched: {$result['anchors']}");

        return self::SUCCESS;
    }
}
