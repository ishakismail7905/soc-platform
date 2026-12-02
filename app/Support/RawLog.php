<?php

namespace App\Support;

/**
 * Writes a decoded alert back to text for the raw log (NFR-3). Returns null when that cannot be
 * done without changing it (a number like 1e400 decodes to INF, which JSON cannot hold), so the
 * caller refuses the alert instead of storing an empty raw log.
 */
final class RawLog
{
    public const CANNOT_KEEP = 'This alert contains a value that cannot be stored unchanged (for example a number out of range).';

    public static function encode(mixed $item): ?string
    {
        try {
            return json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }
}
