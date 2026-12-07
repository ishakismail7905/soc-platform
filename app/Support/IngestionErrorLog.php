<?php

namespace App\Support;

use App\Enums\AlertChannel;
use App\Models\ActivityLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Turns ALERT_REJECTED activity-log rows into the lines of the ingestion error log
 * (wireframe 09): one line per refused alert or row, never the refused values.
 */
final class IngestionErrorLog
{
    public const PERIODS = ['24h' => 24, '7d' => 24 * 7, '30d' => 24 * 30];

    /** @return list<array{time: CarbonInterface, channel: string, where: string, http: int, reason: string}> */
    public static function lines(string $period, int $maxRows = 200): array
    {
        $logs = ActivityLog::where('event', AuditEvent::ALERT_REJECTED)
            ->where('occurred_at', '>=', now()->subHours(self::PERIODS[$period]))
            ->orderByDesc('id')->limit($maxRows)->get();

        return $logs->flatMap(fn (ActivityLog $log) => self::linesFor($log))->values()->all();
    }

    private static function linesFor(ActivityLog $log): Collection
    {
        $p = $log->properties ?? [];
        $base = [
            'time' => $log->occurred_at,
            'channel' => AlertChannel::tryFrom($p['channel'] ?? '')?->label() ?? 'API',
            'http' => (int) ($p['http'] ?? 0),
        ];
        $where = $p['filename'] ?? $p['source'] ?? match (true) {
            isset($p['key_prefix']) => 'unknown key anx_'.$p['key_prefix'].'_…',
            // The per-address limit runs before any key is looked at.
            ($p['reason'] ?? '') === 'rate_limited' && $log->ip_address !== null => 'IP address '.$log->ip_address,
            default => 'no valid key',
        };

        $errors = $p['errors'] ?? [];
        if ($errors === []) {
            return collect([$base + ['where' => $where, 'reason' => self::reasonText($p['reason'] ?? '')
                .(isset($p['attempts']) ? " ({$p['attempts']} attempts from {$log->ip_address} within an hour)" : '')]]);
        }

        return collect($errors)->map(fn (array $e) => $base + [
            'where' => $where.(isset($e['row']) ? ' row '.$e['row'] : '').(isset($e['item']) ? ' item '.$e['item'] : ''),
            'reason' => $e['message'] ?? self::reasonText($p['reason'] ?? ''),
        ]);
    }

    private static function reasonText(string $reason): string
    {
        return match ($reason) {
            'unknown_key' => 'API key not recognised',
            'rate_limited' => 'Rate limit exceeded',
            'too_large' => 'Request larger than 1 MB',
            'invalid_request' => 'Request is not {"alerts": [...]} with 1 to 100 alerts',
            'invalid_file' => 'File could not be read',
            default => 'Rejected',
        };
    }
}
