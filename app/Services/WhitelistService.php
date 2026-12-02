<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\User;
use App\Models\WhitelistEntry;
use App\Support\AuditEvent;
use App\Support\IpRange;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The IP whitelist (FR-4, Section 3.5.3.1): an alert whose source IP is on it is
 * suppressed and no case is opened.
 *
 * A whitelist entry is a deliberate blind spot, so it is kept narrow and visible:
 * ranges broader than /16 (IPv4) or /48 (IPv6) are refused, because 0.0.0.0/0 or
 * a /8 would silence almost every alert; every addition and removal is written to
 * the activity log; entries are removed with a flag and a reason, never deleted.
 */
class WhitelistService
{
    public const MIN_PREFIX_V4 = 16;

    public const MIN_PREFIX_V6 = 48;

    public function __construct(private ActivityLogger $logger) {}

    /** @param array{cidr: string, label: string, client_id?: int|string|null, expires_at?: mixed, reason?: string|null} $data */
    public function add(array $data, User $actor): WhitelistEntry
    {
        $range = IpRange::parse(trim((string) ($data['cidr'] ?? '')));
        if ($range === null) {
            throw ValidationException::withMessages(['cidr' => 'Enter a valid IPv4 or IPv6 address or CIDR range.']);
        }

        $minimum = $range['version'] === 4 ? self::MIN_PREFIX_V4 : self::MIN_PREFIX_V6;
        if ($range['prefix'] < $minimum) {
            throw ValidationException::withMessages([
                'cidr' => "This range is too broad. Use /{$minimum} or narrower, so the whitelist cannot silence most alerts.",
            ]);
        }

        $clientId = isset($data['client_id']) && $data['client_id'] !== '' ? (int) $data['client_id'] : null;

        return DB::transaction(function () use ($data, $range, $clientId, $actor) {
            $entry = new WhitelistEntry([
                'cidr' => $range['cidr'],
                'label' => $data['label'],
                'expires_at' => $data['expires_at'] ?? null,
            ]);
            $entry->forceFill(['client_id' => $clientId, 'created_by' => $actor->id])->save();

            // An all-clients entry has no client_id, so it is not filed under one client in the log.
            $this->logger->log(AuditEvent::WHITELIST_ADDED, $entry, array_filter([
                'client_id' => $clientId,
                'cidr' => $entry->cidr,
                'label' => $entry->label,
                'expires_at' => $entry->expires_at?->format('Y-m-d H:i'),
                'reason' => isset($data['reason']) ? trim((string) $data['reason']) : null,
            ], fn ($v) => $v !== null), $actor);

            return $entry;
        });
    }

    /** Flag the entry as removed; it stops suppressing at once. Removing it twice does nothing. */
    public function remove(WhitelistEntry $entry, string $reason, User $actor): void
    {
        $reason = trim($reason);
        $length = mb_strlen($reason);
        if ($length < 5 || $length > 500) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of 5 to 500 characters.']);
        }

        DB::transaction(function () use ($entry, $reason, $actor) {
            $locked = WhitelistEntry::whereKey($entry->id)->lockForUpdate()->first();
            if ($locked === null || $locked->removed_at !== null) {
                return;
            }

            $locked->forceFill(['removed_at' => now(), 'removed_by' => $actor->id])->save();
            $entry->setRawAttributes($locked->getAttributes(), true);

            $this->logger->log(AuditEvent::WHITELIST_REMOVED, $locked, array_filter([
                'client_id' => $locked->client_id,
                'cidr' => $locked->cidr,
                'label' => $locked->label,
                'reason' => $reason,
            ], fn ($v) => $v !== null), $actor);
        });
    }

    /**
     * The active entry covering the alert's source IP, or null.
     * Entries for the alert's own client win over all-clients entries, then the narrowest range.
     * Platform alerts (no client) are the SOC's own detections and are never suppressed.
     */
    public function match(Alert $alert): ?WhitelistEntry
    {
        if ($alert->client_id === null || $alert->source_ip === null || $alert->source_ip === '') {
            return null;
        }

        return WhitelistEntry::query()
            ->whereNull('removed_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('client_id')->orWhere('client_id', $alert->client_id))
            ->orderBy('id')
            ->get()
            ->filter(fn (WhitelistEntry $e) => IpRange::contains($e->cidr, $alert->source_ip))
            ->sortBy([
                fn ($a, $b) => ($a->client_id === null) <=> ($b->client_id === null),
                fn ($a, $b) => IpRange::prefixLength($b->cidr) <=> IpRange::prefixLength($a->cidr),
                fn ($a, $b) => $a->id <=> $b->id,
            ])
            ->first();
    }
}
