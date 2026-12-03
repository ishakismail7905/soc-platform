<?php

namespace App\Enums;

/**
 * Sprint 3 incident states (decision D-3). An incident is merged into another one,
 * or dismissed when every alert in it turned out to be a false positive. Sprint 4: closed when
 * the IT Manager closes its case, so new alerts form a new incident (correlation only joins open
 * ones); reopening the case reopens it.
 */
enum IncidentStatus: string
{
    case Open = 'open';
    case Merged = 'merged';
    case Dismissed = 'dismissed';
    case Closed = 'closed';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
