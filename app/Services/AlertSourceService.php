<?php

namespace App\Services;

use App\Enums\SourceType;
use App\Models\AlertSource;
use App\Models\User;
use App\Support\AuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Alert sources and their API keys (FR-1 "one key for one source", Table 3.7).
 *
 * A key looks like anx_<prefix>_<secret>. Only the prefix (to find the row and to show
 * on screen) and the SHA-256 hash of the whole key are stored, so a copy of the
 * database does not give anyone a working key. SHA-256 rather than bcrypt: the secret
 * is 40 random characters, so it cannot be guessed from its hash, and a slow hash
 * on every API call would cost the NFR-4 throughput for no gain.
 */
class AlertSourceService
{
    private const KEY_PATTERN = '/^anx_([a-z0-9]{8})_([A-Za-z0-9]{40})$/';

    public function __construct(private ActivityLogger $logger) {}

    /** @return array{0: AlertSource, 1: string} the source and its plain key (shown once) */
    public function register(array $data, User $actor): array
    {
        return DB::transaction(function () use ($data, $actor) {
            [$prefix, $key] = $this->newKey();

            $source = new AlertSource(['name' => $data['name'], 'type' => SourceType::from($data['type'])]);
            $source->forceFill([
                'client_id' => (int) $data['client_id'],
                'is_internal' => false,
                'key_prefix' => $prefix,
                'key_hash' => hash('sha256', $key),
            ])->save();

            $this->logger->log(AuditEvent::SOURCE_REGISTERED, $source, [
                'client_id' => $source->client_id,
                'name' => $source->name,
                'type' => $source->type->value,
                'key_prefix' => $prefix,
            ], $actor);

            return [$source, $key];
        });
    }

    /** Issue a new key; the old one stops working at once. */
    public function rotateKey(AlertSource $source, User $actor): string
    {
        return DB::transaction(function () use ($source, $actor) {
            $this->lockForChange($source);
            $oldPrefix = $source->key_prefix;
            [$prefix, $key] = $this->newKey();

            $source->forceFill([
                'key_prefix' => $prefix,
                'key_hash' => hash('sha256', $key),
                'key_rotated_at' => now(),
            ])->save();

            $this->logger->log(AuditEvent::SOURCE_KEY_ROTATED, $source, [
                'client_id' => $source->client_id,
                'key_prefix' => $prefix,
                'old_key_prefix' => $oldPrefix,
            ], $actor);

            return $key;
        });
    }

    /** Permanent: a revoked key can never come back. Register a new source instead. */
    public function revoke(AlertSource $source, User $actor): void
    {
        DB::transaction(function () use ($source, $actor) {
            $this->lockForChange($source);
            $source->forceFill(['revoked_at' => now()])->save();

            $this->logger->log(AuditEvent::SOURCE_REVOKED, $source, [
                'client_id' => $source->client_id,
                'key_prefix' => $source->key_prefix,
            ], $actor);
        });
    }

    /** The source a key belongs to, or null for a malformed, unknown, rotated or revoked key, or one of a deactivated client. */
    public function findByKey(string $plainKey): ?AlertSource
    {
        if (! preg_match(self::KEY_PATTERN, $plainKey, $m)) {
            return null;
        }

        $source = AlertSource::where('key_prefix', $m[1])
            ->where('is_internal', false)
            ->whereNull('revoked_at')
            ->whereHas('client', fn ($q) => $q->where('is_active', true)) // a deactivated client stops sending alerts
            ->first();

        // Constant-time comparison, so response timing does not leak how much of a hash matched.
        return $source && hash_equals($source->key_hash, hash('sha256', $plainKey)) ? $source : null;
    }

    /** The prefix of a well-formed key, for logging failed attempts without the secret. */
    public static function prefixOf(string $plainKey): ?string
    {
        return preg_match(self::KEY_PATTERN, $plainKey, $m) ? $m[1] : null;
    }

    /**
     * The internal source (revoking it would silence lockout alerts) and revoked ones cannot change.
     * Decided on the locked row, not on the copy loaded with the request: a double click, or a revoke
     * in another tab, may have changed it since (Sprint 2 M-1).
     */
    private function lockForChange(AlertSource $source): void
    {
        $source->setRawAttributes(AlertSource::whereKey($source->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
        abort_if($source->is_internal || $source->isRevoked(), 403);
    }

    /** @return array{0: string, 1: string} */
    private function newKey(): array
    {
        do {
            $prefix = Str::lower(Str::random(8));
        } while (AlertSource::where('key_prefix', $prefix)->exists());

        return [$prefix, 'anx_'.$prefix.'_'.Str::random(40)];
    }
}
