<?php

namespace App\Listeners;

use App\Enums\AlertChannel;
use App\Events\AccountLockedOut;
use App\Models\AlertSource;
use App\Services\AlertIngestor;
use App\Support\AlertPayload;
use RuntimeException;

/**
 * FR-11: an account lockout is raised as a security alert, so the IT Manager sees
 * someone deliberately locking a colleague out (a Sprint 1 known limitation).
 *
 * Section 3.5.3.1 sends platform events "through the same API under their own source key".
 * They go through the same source record, the same validation and the same ingestion
 * service, in-process rather than over HTTP: same checks and raw log, no network hop
 * that could fail, and no usable key for the internal source stored anywhere.
 */
class RaiseLockoutAlert
{
    public function __construct(private AlertIngestor $ingestor) {}

    public function handle(AccountLockedOut $event): void
    {
        // The lockout itself is already done and logged (ACCOUNT_LOCKED). If raising the alert fails,
        // report the error but never turn the user's sign-in into a server error.
        rescue(fn () => $this->raise($event), report: true);
    }

    private function raise(AccountLockedOut $event): void
    {
        $source = AlertSource::where('is_internal', true)->first()
            ?? throw new RuntimeException('The internal SOC Platform alert source is missing; run the migrations.');

        $lockedAt = $event->user->locked_at ?? now();
        $twoFactor = $event->reason === AccountLockedOut::TWO_FACTOR;

        $payload = [
            'external_id' => 'lockout-'.$event->user->id.'-'.$lockedAt->getTimestamp(),
            'severity' => 'medium',
            // Wrong 2FA codes mean the password was right: it has probably leaked.
            'title' => $twoFactor ? 'Account locked after repeated wrong 2FA codes' : 'Account locked after repeated failed sign-ins',
            'event_type' => 'account_lockout',
            'category' => 'Credential Access',
            'asset' => 'SOC platform',
            'asset_type' => 'web_application',
            'username' => $event->user->email,
            'source_ip' => $event->ip,
            'detected_at' => $lockedAt->toIso8601String(),
            'target_role' => $event->user->role?->value,
            'attempts' => (int) ($twoFactor ? $event->user->failed_two_factor_attempts : $event->user->failed_login_attempts),
        ];

        [$data, $errors] = AlertPayload::check($payload);
        if ($data === null) {
            $this->ingestor->rejected(AlertChannel::System, 422, 'invalid_fields', [
                'source' => $source, 'errors' => [['item' => 0, 'errors' => $errors]],
            ]);

            return;
        }

        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->ingestor->ingest($source, null, [['data' => $data, 'raw' => $raw]], AlertChannel::System);
    }
}
