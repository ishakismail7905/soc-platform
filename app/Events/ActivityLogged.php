<?php

namespace App\Events;

use App\Models\ActivityLog;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Raised after every activity-log row is written, so the platform can watch its own
 * audit trail for attacks on itself (decision D-5).
 */
class ActivityLogged
{
    use Dispatchable;

    public function __construct(public ActivityLog $log) {}
}
