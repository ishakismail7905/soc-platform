<?php

namespace App\Support;

use App\Enums\ReportType;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** The day, week (Monday to Sunday) or calendar month a report covers, in MYT. */
final readonly class ReportPeriod
{
    private function __construct(
        public ReportType $type,
        public Carbon $start,
        public Carbon $end, // the first moment after the period
    ) {}

    /** The period of this type that the given moment falls in. */
    public static function containing(ReportType $type, CarbonInterface $moment): self
    {
        $day = Carbon::instance($moment)->setTimezone(config('app.timezone'))->startOfDay();

        return match ($type) {
            ReportType::Daily => new self($type, $day, $day->copy()->addDay()),
            ReportType::Weekly => new self($type, $start = $day->copy()->startOfWeek(CarbonInterface::MONDAY), $start->copy()->addWeek()),
            ReportType::MonthlyClient => new self($type, $start = $day->copy()->startOfMonth(), $start->copy()->addMonth()),
            ReportType::Incident => throw new \InvalidArgumentException('An incident report has no period.'),
        };
    }

    /** The last period of this type that is over. */
    public static function lastCompleted(ReportType $type): self
    {
        return self::containing($type, now())->previous();
    }

    public function previous(): self
    {
        return self::containing($this->type, $this->start->copy()->subDay());
    }

    public function isOver(): bool
    {
        return $this->end->lessThanOrEqualTo(now());
    }

    public function lastDay(): Carbon
    {
        return $this->end->copy()->subDay();
    }

    /** "1 Nov 2026", "26 Oct – 1 Nov 2026" or "October 2026". */
    public function label(): string
    {
        return match ($this->type) {
            ReportType::Daily => $this->start->format('j M Y'),
            ReportType::Weekly => $this->start->format($this->start->year === $this->lastDay()->year ? 'j M' : 'j M Y').' – '.$this->lastDay()->format('j M Y'),
            default => $this->start->format('F Y'),
        };
    }

    /**
     * Steps for the trend table: six hours in a day, days in a week, 7-day blocks in a month.
     *
     * @return list<array{label: string, start: Carbon, end: Carbon}>
     */
    public function steps(): array
    {
        $steps = [];
        for ($from = $this->start->copy(); $from->lessThan($this->end); $from = $to) {
            $to = match ($this->type) {
                ReportType::Daily => $from->copy()->addHours(6),
                ReportType::Weekly => $from->copy()->addDay(),
                default => $from->copy()->addWeek()->min($this->end)->copy(),
            };
            $steps[] = ['start' => $from, 'end' => $to, 'label' => match ($this->type) {
                ReportType::Daily => $from->format('H:i').' – '.$to->copy()->subMinute()->format('H:i'),
                ReportType::Weekly => $from->format('D j M'),
                default => $from->isSameDay($to->copy()->subDay()) ? $from->format('j M') : $from->format('j').' – '.$to->copy()->subDay()->format('j M'),
            }];
        }

        return $steps;
    }
}
