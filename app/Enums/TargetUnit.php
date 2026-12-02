<?php

namespace App\Enums;

/**
 * Units for response targets (FR-9). Minutes and hours are calendar time; working days are
 * Monday to Friday (wireframe 13, decision D-3).
 */
enum TargetUnit: string
{
    case Minutes = 'minutes';
    case Hours = 'hours';
    case WorkingDays = 'working_days';

    public function label(): string
    {
        return match ($this) {
            self::Minutes => 'minutes',
            self::Hours => 'hours',
            self::WorkingDays => 'working days',
        };
    }

    /** "15 minutes", "1 hour", "3 working days". */
    public function format(int $value): string
    {
        $label = $this->label();

        return $value.' '.($value === 1 ? rtrim($label, 's') : $label);
    }

    /** Sensible upper bounds for one target: a day in minutes, 30 days in hours, 30 working days. */
    public function max(): int
    {
        return match ($this) {
            self::Minutes => 1440,
            self::Hours => 720,
            self::WorkingDays => 30,
        };
    }

    /** Calendar length in minutes, or null for working days (they depend on the weekday). */
    public function calendarMinutes(int $value): ?int
    {
        return match ($this) {
            self::Minutes => $value,
            self::Hours => $value * 60,
            self::WorkingDays => null,
        };
    }
}
