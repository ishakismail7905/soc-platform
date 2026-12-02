<?php

namespace App\Enums;

/**
 * Where a case stands against one response target (FR-9): not yet near, near (75% used),
 * breached, or met in time.
 */
enum TargetFlag: string
{
    case None = 'none';
    case Near = 'near';
    case Breached = 'breached';
    case Met = 'met';

    public function label(): string
    {
        return match ($this) {
            self::None => 'On track',
            self::Near => 'Near target',
            self::Breached => 'Breached',
            self::Met => 'Met',
        };
    }
}
