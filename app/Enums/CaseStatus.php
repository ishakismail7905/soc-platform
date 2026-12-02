<?php

namespace App\Enums;

/**
 * Case states. FR-8: Open, In Progress, Resolved, Closed and reopen (back to Open).
 * Merged and dismissed come from Sprint 3 (decision D-3): an incident merged into another
 * or made only of false positives.
 */
enum CaseStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
    case Closed = 'closed';
    case Merged = 'merged';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::InProgress => 'In Progress',
            self::Resolved => 'Resolved',
            self::Closed => 'Closed',
            self::Merged => 'Merged',
            self::Dismissed => 'Dismissed',
        };
    }
}
