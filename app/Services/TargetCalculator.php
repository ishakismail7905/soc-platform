<?php

namespace App\Services;

use App\Enums\TargetUnit;
use App\Models\IncidentCase;
use App\Models\ResponseTarget;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Turns a case's severity and client into acknowledgement and resolution due times (FR-9).
 *
 * Minutes and hours are calendar time. Working days are Monday to Friday (wireframe 13, D-3):
 * N working days from a weekday lands on the same clock time N weekdays later; a case opened
 * on Saturday or Sunday starts counting from Monday 00:00. Public holidays are not counted
 * (known limitation). All the day arithmetic is done in the app timezone (MYT).
 */
class TargetCalculator
{
    /** The client's override for this severity, else the default row. */
    public function targetFor(IncidentCase $case): ResponseTarget
    {
        return ResponseTarget::where('severity', $case->severity->value)
            ->where(fn ($q) => $q->whereNull('client_id')->when($case->client_id, fn ($q) => $q->orWhere('client_id', $case->client_id)))
            ->orderByRaw('client_id is null') // the override (non-null) first
            ->firstOrFail();
    }

    /**
     * @return array{ack: Carbon, resolve: Carbon, ack_unit: TargetUnit, resolve_unit: TargetUnit}
     */
    public function dueTimes(IncidentCase $case, CarbonInterface $from): array
    {
        $target = $this->targetFor($case);

        return [
            'ack' => $this->add($from, $target->ack_value, $target->ack_unit),
            'resolve' => $this->add($from, $target->resolve_value, $target->resolve_unit),
            'ack_unit' => $target->ack_unit,
            'resolve_unit' => $target->resolve_unit,
        ];
    }

    /**
     * Share of the target used so far, in percent (over 100 once breached, 0 before the start).
     * For working-day targets only Monday-to-Friday time counts, so a weekend does not use it up.
     */
    public function usedPercent(Carbon $start, Carbon $due, Carbon $now, TargetUnit $unit = TargetUnit::Minutes): float
    {
        $workingDays = $unit === TargetUnit::WorkingDays;
        $total = $workingDays ? $this->weekdaySeconds($start, $due) : $due->getTimestamp() - $start->getTimestamp();
        $used = $workingDays ? $this->weekdaySeconds($start, $now) : $now->getTimestamp() - $start->getTimestamp();

        if ($total <= 0) {
            return $now->greaterThanOrEqualTo($due) ? 100.0 : 0.0;
        }

        return max(0.0, $used / $total * 100);
    }

    /**
     * The length of a target in its own unit, worked back from its start and due time:
     * "15 minutes", "4 hours", "3 working days" (for the case page, which stores due times, not values).
     */
    public function length(CarbonInterface $start, CarbonInterface $due, TargetUnit $unit): string
    {
        $seconds = $unit === TargetUnit::WorkingDays
            ? $this->weekdaySeconds($start, $due)
            : $due->getTimestamp() - $start->getTimestamp();
        $value = (int) round($seconds / match ($unit) {
            TargetUnit::Minutes => 60,
            TargetUnit::Hours => 3600,
            TargetUnit::WorkingDays => 86400,
        });

        return $unit->format(max(0, $value));
    }

    public function add(CarbonInterface $from, int $value, TargetUnit $unit): Carbon
    {
        $at = $this->local($from);

        return match ($unit) {
            TargetUnit::Minutes => $at->addMinutes($value),
            TargetUnit::Hours => $at->addHours($value),
            TargetUnit::WorkingDays => $this->addWorkingDays($at, $value),
        };
    }

    private function addWorkingDays(Carbon $at, int $days): Carbon
    {
        if ($at->isWeekend()) {
            $at = $at->next(CarbonInterface::MONDAY)->startOfDay();
        }

        while ($days > 0) {
            $at->addDay();
            if (! $at->isWeekend()) {
                $days--;
            }
        }

        return $at;
    }

    /** Seconds between two moments that fall on Monday to Friday (MYT). */
    private function weekdaySeconds(CarbonInterface $from, CarbonInterface $to): int
    {
        $from = $this->local($from);
        $to = $this->local($to);
        if ($to->lessThanOrEqualTo($from)) {
            return 0;
        }

        $seconds = 0;
        for ($day = $from->copy()->startOfDay(); $day->lessThan($to); $day->addDay()) {
            if ($day->isWeekend()) {
                continue;
            }
            $start = $from->greaterThan($day) ? $from : $day;
            $end = $day->copy()->addDay();
            $end = $to->lessThan($end) ? $to : $end;
            $seconds += max(0, $end->getTimestamp() - $start->getTimestamp());
        }

        return $seconds;
    }

    private function local(CarbonInterface $time): Carbon
    {
        return Carbon::instance($time)->copy()->setTimezone(config('app.timezone'));
    }
}
