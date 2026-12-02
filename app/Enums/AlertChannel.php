<?php

namespace App\Enums;

/** Which door an alert came in through. All of them use the same validation (FR-1). */
enum AlertChannel: string
{
    case Api = 'api';
    case Upload = 'upload';
    case System = 'system';
    case Simulator = 'simulator';

    public function label(): string
    {
        return match ($this) {
            self::Api => 'API',
            self::Upload => 'Upload',
            self::System => 'Platform event',
            self::Simulator => 'Simulator',
        };
    }
}
