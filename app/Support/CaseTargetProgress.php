<?php

namespace App\Support;

use App\Enums\CaseStatus;
use App\Enums\TargetUnit;
use App\Models\IncidentCase;
use App\Services\TargetCalculator;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The "Response targets" panel on the case page (wireframe 11): one row each for acknowledgement
 * and resolution with a heading ("Acknowledge (15 minutes)"), a state ("Met · 7 of 15 min",
 * "18% used · due 18:09") and a percentage for a <progress> bar (no inline CSS, CSP).
 */
final class CaseTargetProgress
{
    private function __construct(
        public readonly string $heading,
        public readonly string $state,
        public readonly int $percent,
        public readonly bool $alarm = false,
        public readonly bool $breached = false,
    ) {}

    /** @return array{ack: self, resolve: self}|null null when the case has no due times (opened before targets existed) or no running target (merged, dismissed) */
    public static function for(IncidentCase $case, ?CarbonInterface $now = null): ?array
    {
        if (in_array($case->status, [CaseStatus::Merged, CaseStatus::Dismissed], true)) {
            return null;
        }
        if ($case->ack_due_at === null || $case->resolve_due_at === null) {
            return null;
        }
        $now = Carbon::instance($now ?? now());
        $start = $case->timerStart();

        return [
            'ack' => self::row('Acknowledge', $start, $case->ack_due_at, $case->ack_unit, $case->acknowledged_at, $now),
            'resolve' => self::row('Resolve', $start, $case->resolve_due_at, $case->resolve_unit, $case->resolved_at, $now),
        ];
    }

    /** The acknowledgement target's length as an adjective: "15-minute", "4-hour", "1-working-day". */
    public static function hyphenated(IncidentCase $case): string
    {
        $unit = $case->ack_unit ?? TargetUnit::Minutes;
        $length = app(TargetCalculator::class)->length($case->timerStart(), $case->ack_due_at, $unit);
        [$value] = explode(' ', $length, 2);

        return $value.'-'.str_replace(' ', '-', rtrim($unit->label(), 's'));
    }

    private static function row(string $name, Carbon $start, Carbon $due, ?TargetUnit $unit, ?Carbon $doneAt, Carbon $now): self
    {
        $calculator = app(TargetCalculator::class);
        $unit ??= TargetUnit::Minutes;
        $length = $calculator->length($start, $due, $unit);
        $heading = "{$name} ({$length})";
        $used = $calculator->usedPercent($start, $due, $doneAt ?? $now, $unit);
        $bar = (int) min(100, floor($used));

        if ($doneAt !== null) {
            $workingDays = $unit === TargetUnit::WorkingDays;
            $took = $workingDays ? (string) round($calculator->weekdaySeconds($start, $doneAt) / 86400, 1) : self::took($start, $doneAt);

            return $doneAt->lessThanOrEqualTo($due)
                ? new self($heading, "Met · {$took} of {$length}", $bar)
                : new self($heading, 'Breached · took '.$took.($workingDays ? ' working days' : ''), 100, true, true);
        }

        if ($now->greaterThanOrEqualTo($due)) {
            return new self($heading, 'Breached · was due '.self::local($due), 100, true, true);
        }

        return new self($heading, ((int) floor($used)).'% used · due '.self::local($due), $bar,
            $used >= (float) config('soc.targets.near_percent'));
    }

    /** "7 min", "3.5 h", "2.1 d" of calendar time from the timer start. */
    private static function took(Carbon $start, Carbon $end): string
    {
        $minutes = max(0, (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60));

        return match (true) {
            $minutes < 60 => $minutes.' min',
            $minutes < 48 * 60 => round($minutes / 60, 1).' h',
            default => round($minutes / 1440, 1).' d',
        };
    }

    private static function local(Carbon $time): string
    {
        $local = $time->copy()->setTimezone(config('app.timezone'));

        return $local->isSameDay(now()->setTimezone(config('app.timezone'))) ? $local->format('H:i') : $local->format('d M H:i');
    }
}
