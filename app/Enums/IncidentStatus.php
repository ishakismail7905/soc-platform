<?php

namespace App\Enums;

/**
 * Sprint 3 incident states (decision D-3). An incident is merged into another one,
 * or dismissed when every alert in it turned out to be a false positive.
 */
enum IncidentStatus: string
{
    case Open = 'open';
    case Merged = 'merged';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
