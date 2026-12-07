<?php

namespace App\Support;

use App\Enums\CaseStatus;
use App\Enums\TargetFlag;
use App\Enums\TargetUnit;
use App\Models\IncidentCase;
use App\Services\TargetCalculator;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The "Response target" cell on the case list (wireframe 10, FR-9).
 *
 * Open and not yet acknowledged: the acknowledgement target counts. Acknowledged and still open or
 * in progress: the resolution target counts. Past due shows "ACK BREACHED" / "RESOLVE BREACHED",
 * from the near threshold (75%) "78% USED", otherwise the time left ("Ack in 12 min",
 * "Resolve in 3.3 h", "Resolve in 2 d"). Resolved and closed cases show whether resolution was met.
 * The cell is worked out from the due times each time; the stored flags (set by the monitor) only
 * add to it, so a breach shows even before the monitor has run.
 */
final class CaseTargetCell
{
    private function __construct(
        public readonly string $label,
        public readonly bool $alarm = false,
        public readonly string $hint = '',
        public readonly ?int $percent = null, // used so far, for the clock bar; null when nothing is running
        public readonly bool $breached = false,
    ) {}

    public static function for(IncidentCase $case, ?CarbonInterface $now = null): self
    {
        $now = Carbon::instance($now ?? now());

        if ($case->ack_due_at === null || $case->resolve_due_at === null) {
            return new self('—', hint: 'No response target (case opened before targets existed)');
        }

        return match ($case->status) {
            CaseStatus::Open, CaseStatus::InProgress => $case->acknowledged_at === null && $case->status === CaseStatus::Open
                ? self::running('Ack', 'acknowledgement', $case->timerStart(), $case->ack_due_at, $case->ack_unit, $case->ack_flag, $now)
                : self::running('Resolve', 'resolution', $case->timerStart(), $case->resolve_due_at, $case->resolve_unit, $case->resolve_flag, $now),
            CaseStatus::Resolved, CaseStatus::Closed => self::finished($case),
            default => new self('—'),
        };
    }

    private static function running(string $short, string $name, Carbon $start, Carbon $due, ?TargetUnit $unit, ?TargetFlag $flag, Carbon $now): self
    {
        if ($flag === TargetFlag::Breached || $now->greaterThanOrEqualTo($due)) {
            return new self(strtoupper($short).' BREACHED', true, "The {$name} target was due ".self::local($due).' MYT', breached: true);
        }

        // Null unit = a case from before units were stored: counted as calendar time.
        $used = app(TargetCalculator::class)->usedPercent($start, $due, $now, $unit ?? TargetUnit::Minutes);
        if ($flag === TargetFlag::Near || $used >= (float) config('soc.targets.near_percent')) {
            return new self(((int) floor($used)).'% USED', true, "Of the {$name} target, due ".self::local($due).' MYT', (int) min(100, floor($used)));
        }

        return new self($short.' in '.self::remaining($now, $due), hint: "The {$name} target is due ".self::local($due).' MYT', percent: (int) min(100, floor($used)));
    }

    private static function finished(IncidentCase $case): self
    {
        $breached = $case->resolve_flag === TargetFlag::Breached
            || ($case->resolved_at !== null && $case->resolved_at->greaterThan($case->resolve_due_at));

        return $breached
            ? new self('Resolve breached', hint: 'Resolved after the resolution target')
            : new self('Met', hint: 'Resolved within the resolution target');
    }

    /** "12 min", "3.3 h" or "2 d" of calendar time left. */
    private static function remaining(Carbon $now, Carbon $due): string
    {
        $minutes = (int) ceil(($due->getTimestamp() - $now->getTimestamp()) / 60);

        return match (true) {
            $minutes < 60 => $minutes.' min',
            $minutes < 48 * 60 => self::decimal($minutes / 60).' h',
            default => self::decimal($minutes / 1440).' d',
        };
    }

    private static function decimal(float $value): string
    {
        $rounded = round($value, 1);

        return $rounded == floor($rounded) ? (string) (int) $rounded : number_format($rounded, 1);
    }

    private static function local(Carbon $time): string
    {
        return $time->copy()->setTimezone(config('app.timezone'))->format('d M H:i');
    }
}
