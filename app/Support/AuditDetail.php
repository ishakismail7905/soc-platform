<?php

namespace App\Support;

use App\Models\ActivityLog;

/** One readable line for the "Detail" column of the activity log (wireframe 15). */
final class AuditDetail
{
    public static function summarise(ActivityLog $log): string
    {
        $properties = $log->properties ?? [];

        // PERMISSION_CHANGE: "role: soc_analyst → it_manager"
        if (isset($properties['field']) && array_key_exists('from', $properties)) {
            return $properties['field'].': '.self::show($properties['from']).' → '.self::show($properties['to'] ?? null)
                .(isset($properties['reason']) ? ' · reason: '.self::show($properties['reason']) : '');
        }

        unset($properties['client_id'], $properties['target_role']); // shown in their own columns

        return self::line($properties);
    }

    /** "label: Office NAT · threshold: 5 → 6". Used by the rules change history too. */
    public static function line(array $properties): string
    {
        return collect($properties)
            ->map(fn ($value, $key) => str_replace('_', ' ', (string) $key).': '.self::show($value))
            ->join(' · ');
    }

    private static function show(mixed $value): string
    {
        return match (true) {
            // RULE_UPDATE: {"threshold": {"from": 5, "to": 6}} reads "threshold: 5 → 6".
            is_array($value) && array_keys($value) === ['from', 'to'] => self::show($value['from']).' → '.self::show($value['to']),
            is_array($value) => $value === [] ? 'none' : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            is_bool($value) => $value ? 'yes' : 'no',
            $value === null => '—',
            default => (string) $value,
        };
    }
}
