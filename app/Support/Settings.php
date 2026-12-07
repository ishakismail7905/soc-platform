<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * System settings changed at run time by the Super Admin. Only the keys in DEFAULTS exist, and
 * the default is the safe choice: it applies when nothing is stored or the stored value has the
 * wrong type. Plan 6 (wireframe 18) adds more keys here.
 */
final class Settings
{
    public const PORTAL_COMMENTS = 'portal.comments_enabled';

    private const DEFAULTS = [
        self::PORTAL_COMMENTS => false,
    ];

    private const CACHE_KEY = 'soc.settings';

    /** Cleared on every change; the short life only bounds a read that raced with one. */
    private const CACHE_SECONDS = 60;

    public static function get(string $key): mixed
    {
        self::mustExist($key);
        $stored = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => Setting::all()->pluck('value', 'key')->all());

        return self::safe($key, $stored[$key] ?? null);
    }

    /** Straight from the database, for the check that decides whether a write is allowed. */
    public static function fresh(string $key): mixed
    {
        self::mustExist($key);

        return self::safe($key, Setting::where('key', $key)->first()?->value);
    }

    /** Returns false when the value was already set: nothing is written or logged. */
    public static function set(string $key, mixed $value, User $actor): bool
    {
        self::mustExist($key);
        if (get_debug_type($value) !== get_debug_type(self::DEFAULTS[$key])) {
            throw new InvalidArgumentException("Wrong type for setting {$key}.");
        }

        return DB::transaction(function () use ($key, $value, $actor) {
            $setting = Setting::where('key', $key)->lockForUpdate()->first() ?? new Setting;
            $from = self::safe($key, $setting->value);
            if ($from === $value) {
                return false;
            }

            $setting->forceFill(['key' => $key, 'value' => $value, 'updated_by' => $actor->id])->save();
            DB::afterCommit(function () use ($key, $from, $value, $actor) {
                Cache::forget(self::CACHE_KEY);
                app(ActivityLogger::class)->log(AuditEvent::SETTINGS_UPDATED, null, ['field' => $key, 'from' => $from, 'to' => $value], $actor);
            });

            return true;
        });
    }

    private static function safe(string $key, mixed $value): mixed
    {
        $default = self::DEFAULTS[$key];

        return get_debug_type($value) === get_debug_type($default) ? $value : $default;
    }

    private static function mustExist(string $key): void
    {
        if (! array_key_exists($key, self::DEFAULTS)) {
            throw new InvalidArgumentException("Unknown setting {$key}.");
        }
    }
}
