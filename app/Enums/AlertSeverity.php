<?php

namespace App\Enums;

/**
 * The standard severity every alert is normalised to (Section 3.5.3.1, FR-2).
 */
enum AlertSeverity: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Critical = 'critical';

    public function label(): string
    {
        return strtoupper($this->value);
    }

    /** Badges always carry the text label too, never colour alone. */
    public function badgeClass(): string
    {
        return match ($this) {
            self::Low => 'text-bg-light border',
            self::Medium => 'text-bg-secondary',
            self::High => 'text-bg-dark',
            self::Critical => 'text-bg-danger',
        };
    }
}
