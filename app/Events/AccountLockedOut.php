<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Raised when an account locks after too many failed logins (FR-11) or wrong 2FA codes (FR-12).
 * RaiseLockoutAlert turns it into a security alert in the alert queue.
 */
class AccountLockedOut
{
    use Dispatchable;

    public const PASSWORD = 'password';

    public const TWO_FACTOR = 'two_factor';

    public function __construct(public User $user, public ?string $ip, public string $reason = self::PASSWORD) {}
}
