<?php

namespace App\Listeners;

use App\Events\AccountLockedOut;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\AuditEvent;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;

/**
 * Laravel finds each handle* method automatically and listens for the event
 * named in its type hint, so nothing needs registering in a provider.
 */
class RecordTwoFactorEvents
{
    public function __construct(private ActivityLogger $logger) {}

    public function handleConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        $this->logger->log(AuditEvent::AUTH_2FA_ENABLED, $event->user);
    }

    public function handleDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        $this->logger->log(AuditEvent::AUTH_2FA_DISABLED, $event->user);
    }

    /**
     * Right password, wrong code: someone may have the password but not the phone.
     * The 5th wrong code in a row locks the account like 5 wrong passwords do (FR-11), raises the
     * lockout alert and ends this sign-in, so the code cannot be guessed at the rate limit for ever.
     */
    public function handleFailed(TwoFactorAuthenticationFailed $event): void
    {
        $user = $event->user;
        $this->logger->log(AuditEvent::AUTH_2FA_FAILED, $user);

        // Atomic +1 in the database, so two simultaneous guesses can't both read "4".
        User::whereKey($user->id)->increment('failed_two_factor_attempts');
        $attempts = (int) $user->fresh()->failed_two_factor_attempts;
        if ($attempts < (int) config('soc.lockout.max_attempts')) {
            return;
        }

        $user->forceFill(['locked_at' => now(), 'failed_two_factor_attempts' => $attempts])->saveQuietly();
        $this->logger->log(AuditEvent::AUTH_LOCKOUT, $user, ['attempts' => $attempts, 'reason' => 'two_factor']);
        AccountLockedOut::dispatch($user, request()->ip(), AccountLockedOut::TWO_FACTOR);

        // End the challenge: without these the next correct code would still sign the person in.
        request()->session()->forget(['login.id', 'login.remember']);
    }

    /** A correct code or recovery code: the guessing count starts again. */
    public function handleValidCode(ValidTwoFactorAuthenticationCodeProvided $event): void
    {
        if ($event->user->failed_two_factor_attempts > 0) {
            $event->user->forceFill(['failed_two_factor_attempts' => 0])->saveQuietly();
        }
    }

    public function handleRecoveryCodeUsed(RecoveryCodeReplaced $event): void
    {
        // Never log the code itself: it is a credential.
        $this->logger->log(AuditEvent::AUTH_RECOVERY_CODE_USED, $event->user);
    }
}
