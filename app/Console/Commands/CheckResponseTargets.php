<?php

namespace App\Console\Commands;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\TargetFlag;
use App\Enums\TargetUnit;
use App\Models\IncidentCase;
use App\Services\ActivityLogger;
use App\Services\TargetCalculator;
use App\Support\AuditEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * The response-target monitor (FR-9, Section 3.5.3.2). Runs every minute from the scheduler.
 *
 * For each Open or In Progress case it flags a target "near" once 75% (config) of it is used and
 * "breached" once it is past due, and logs TARGET_NEAR / TARGET_BREACH with the case as subject.
 * A flag only moves forward (none → near → breached), so each target is logged once per timer run;
 * a reopen or severity change clears the flags and the monitor watches the new targets.
 * Open cases are checked for both targets; In Progress cases only for resolution, because the
 * acknowledgement was settled (met or breached) when it was made. Resolved, Closed, Merged and
 * Dismissed cases are not checked, nor cases without due times (opened before targets existed).
 *
 * No locks are held: each flag is written with a compare-and-set UPDATE that only matches if the
 * case is still in the state that was judged (same flag, same due time, still running). If a person
 * acknowledged, resolved or changed the case in between, the update matches nothing and nothing is
 * logged. The log row is written after that single-statement update has committed, so the monitor
 * never takes the client lock and cannot deadlock with CaseService (Plan 3 lesson F2).
 */
class CheckResponseTargets extends Command
{
    protected $signature = 'soc:check-targets';

    protected $description = 'Flag cases near or past their response targets and log each new flag';

    private const NAMES = ['ack' => 'acknowledgement', 'resolve' => 'resolution'];

    public function handle(TargetCalculator $calculator, ActivityLogger $logger): int
    {
        $now = now();
        $flagged = 0;

        IncidentCase::query()
            ->whereIn('status', [CaseStatus::Open->value, CaseStatus::InProgress->value])
            ->whereNotNull('ack_due_at')
            ->whereNotNull('resolve_due_at')
            ->chunkById(200, function ($cases) use ($calculator, $logger, $now, &$flagged) {
                foreach ($cases as $case) {
                    if ($case->status === CaseStatus::Open && $case->acknowledged_at === null) {
                        $flagged += $this->check($case, 'ack', $calculator, $logger, $now);
                    }
                    if ($case->resolved_at === null) {
                        $flagged += $this->check($case, 'resolve', $calculator, $logger, $now);
                    }
                }
            });

        $this->info("Flagged {$flagged} response target(s).");

        return self::SUCCESS;
    }

    private function check(IncidentCase $case, string $target, TargetCalculator $calculator, ActivityLogger $logger, Carbon $now): int
    {
        $current = $case->{$target.'_flag'} ?? TargetFlag::None;
        if (! in_array($current, [TargetFlag::None, TargetFlag::Near], true)) {
            return 0; // met or already breached
        }

        $due = $case->{$target.'_due_at'};
        // Null unit = a case from before units were stored: counted as calendar time.
        $used = $calculator->usedPercent($case->timerStart(), $due, $now, $case->{$target.'_unit'} ?? TargetUnit::Minutes);

        $new = match (true) {
            $now->greaterThanOrEqualTo($due) => TargetFlag::Breached,
            $used >= (float) config('soc.targets.near_percent') => TargetFlag::Near,
            default => $current,
        };
        if ($new === $current) {
            return 0;
        }

        $changed = IncidentCase::whereKey($case->id)
            ->where($target.'_flag', $current->value)
            ->where($target.'_due_at', $due)
            ->when($target === 'ack',
                fn ($q) => $q->where('status', CaseStatus::Open->value)->whereNull('acknowledged_at'),
                fn ($q) => $q->whereIn('status', [CaseStatus::Open->value, CaseStatus::InProgress->value])->whereNull('resolved_at'))
            ->toBase()
            ->update([$target.'_flag' => $new->value]);

        if ($changed !== 1) {
            return 0; // someone changed the case in the meantime
        }

        $logger->log($new === TargetFlag::Breached ? AuditEvent::TARGET_BREACH : AuditEvent::TARGET_NEAR, $case, [
            'client_id' => $case->client_id,
            'case' => $case->reference(),
            'severity' => $case->severity->value,
            'target' => self::NAMES[$target],
            'flag' => ['from' => $current->value, 'to' => $new->value],
            'used_percent' => (int) floor($used),
            'due_at' => $due->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i').' MYT',
            // D-2: no CEO account, so Critical escalations are marked for the IT Manager to pass on.
            'escalate_to_ceo' => $case->severity === AlertSeverity::Critical,
        ]);

        return 1;
    }
}
