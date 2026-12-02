<?php

namespace App\Listeners;

use App\Enums\AlertChannel;
use App\Events\ActivityLogged;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\User;
use App\Services\AlertIngestor;
use App\Support\AlertPayload;
use App\Support\AuditEvent;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Decision D-5: the platform watches its own activity log for three attacks on itself and
 * raises each as an internal alert through the SOC Platform source, the same path as the
 * lockout alert (RaiseLockoutAlert). The alerts then go through correlation like any other.
 *
 * - password spraying: many failed sign-ins with unknown emails from one IP;
 * - 2FA guessing: repeated wrong 2FA codes for one account, so its password has probably leaked;
 * - IDOR probing: one signed-in user refused again and again (other clients' records, other pages).
 *
 * Only these three event codes are looked at. Ingesting an alert writes other codes
 * (ALERT_REJECTED, INCIDENT_CREATED), so this listener can never trigger itself.
 */
class DetectPlatformAbuse
{
    public function __construct(private AlertIngestor $ingestor) {}

    public function handle(ActivityLogged $event): void
    {
        $log = $event->log;
        if (! in_array($log->event, [AuditEvent::AUTH_FAILED, AuditEvent::AUTH_2FA_FAILED, AuditEvent::ACCESS_DENIED], true)) {
            return;
        }

        // The event is already logged. A detection failure is reported, never shown to the user.
        rescue(fn () => $this->detect($log), report: true);
    }

    private function detect(ActivityLog $log): void
    {
        match ($log->event) {
            AuditEvent::AUTH_FAILED => $this->passwordSpraying($log),
            AuditEvent::AUTH_2FA_FAILED => $this->twoFactorGuessing($log),
            AuditEvent::ACCESS_DENIED => $this->idorProbing($log),
        };
    }

    private function passwordSpraying(ActivityLog $log): void
    {
        // Failures against real accounts are handled by the lockout alert; spraying is unknown emails.
        if (($log->properties['reason'] ?? null) !== 'unknown' || $log->ip_address === null) {
            return;
        }

        $this->checkWindow($log, 'password_spraying', $log->ip_address,
            fn (Builder $q) => $q->where('event', AuditEvent::AUTH_FAILED)
                ->where('ip_address', $log->ip_address)
                ->where('properties->reason', 'unknown'),
            fn (int $count, int $minutes) => [
                'severity' => 'high',
                'title' => 'Possible password spraying against the SOC platform',
                // Counts only: the typed emails stay out of the alert, because a typed "email"
                // is sometimes a password entered in the wrong field.
                'description' => "{$count} failed sign-ins with unknown email addresses from one IP address within {$minutes} minutes.",
                'event_type' => 'auth_failure',
                'category' => 'Credential Access',
            ]);
    }

    private function twoFactorGuessing(ActivityLog $log): void
    {
        $user = $log->subject_type === (new User)->getMorphClass() ? User::find($log->subject_id) : null;
        if ($user === null) {
            return;
        }

        $this->checkWindow($log, 'two_factor_guessing', (string) $user->id,
            fn (Builder $q) => $q->where('event', AuditEvent::AUTH_2FA_FAILED)
                ->where('subject_type', $log->subject_type)
                ->where('subject_id', $user->id),
            fn (int $count, int $minutes) => [
                'severity' => 'high',
                'title' => 'Repeated wrong 2FA codes: the account password may have leaked',
                'description' => "{$count} wrong two-factor codes for one account within {$minutes} minutes, each after a correct password.",
                'event_type' => 'auth_failure',
                'category' => 'Credential Access',
                'username' => $user->email,
                'target_role' => $user->role?->value,
            ]);
    }

    private function idorProbing(ActivityLog $log): void
    {
        $user = $log->user_id ? User::find($log->user_id) : null;
        if ($user === null) {
            return;
        }

        $this->checkWindow($log, 'idor_probing', (string) $user->id,
            fn (Builder $q) => $q->where('event', AuditEvent::ACCESS_DENIED)->where('user_id', $user->id),
            fn (int $count, int $minutes) => [
                'severity' => 'medium',
                'title' => 'Repeated refused requests: possible probing of other records',
                'description' => "{$count} requests refused for one signed-in user within {$minutes} minutes.",
                'event_type' => 'policy_violation',
                'category' => 'Discovery',
                'username' => $user->email,
                'actor_role' => $user->role?->value,
            ]);
    }

    /**
     * Count matching log rows in the last window_minutes; at the threshold, raise one alert.
     * The external_id carries the start of a fixed window, so later attempts in the same window
     * hit the existing alert (unique per source) instead of raising another.
     *
     * @param  callable(Builder): Builder  $filter
     * @param  callable(int, int): array  $fields
     */
    private function checkWindow(ActivityLog $log, string $kind, string $key, callable $filter, callable $fields): void
    {
        $threshold = (int) config("soc.detections.{$kind}.threshold");
        $minutes = (int) config("soc.detections.{$kind}.window_minutes");
        $at = $log->occurred_at;

        // Bounded by time first: with the (event, occurred_at) index MySQL reads only this window's
        // rows of the event, not every such row ever logged (review finding F5).
        $count = $filter(ActivityLog::query()->where('occurred_at', '>', $at->copy()->subMinutes($minutes)))
            ->where('id', '<=', $log->id)
            ->count();
        if ($count < $threshold) {
            return;
        }

        $source = AlertSource::where('is_internal', true)->first()
            ?? throw new RuntimeException('The internal SOC Platform alert source is missing; run the migrations.');

        $seconds = $minutes * 60;
        $externalId = $kind.'-'.$key.'-'.intdiv($at->getTimestamp(), $seconds) * $seconds;
        if (Alert::where('alert_source_id', $source->id)->where('external_id', $externalId)->exists()) {
            return; // already raised for this window
        }

        $payload = $fields($count, $minutes) + [
            'external_id' => $externalId,
            'detection' => $kind,
            'asset' => 'SOC platform',
            'asset_type' => 'web_application',
            'source_ip' => $log->ip_address,
            'detected_at' => $at->toIso8601String(),
            'attempts' => $count,
            'window_minutes' => $minutes,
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
