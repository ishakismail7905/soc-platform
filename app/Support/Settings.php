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
 *X
 */
final class Settings
{
    public const PORTAL_COMMENTS = 'portal.comments_enabled';

    // NFR-7: alerts 90 days online, then 1 year archived; cases at least 2 years after closing.
    // The activity log has no setting because it is never purged.
    public const ALERTS_ONLINE_DAYS = 'retention.alerts_online_days';

    public const ALERTS_ARCHIVE_YEARS = 'retention.alerts_archive_years';

    public const CASES_YEARS = 'retention.cases_years';

    private const DEFAULTS = [
        self::PORTAL_COMMENTS => false,
        self::ALERTS_ONLINE_DAYS => 90,
        self::ALERTS_ARCHIVE_YEARS => 1,
        self::CASES_YEARS => 2,
    ];

    /**
     * [lowest, highest] for whole-number settings. The form validates against the same numbers.
     * 35 days, so last month is still complete when its report is made on the 1st.
     */
    public const LIMITS = [
        self::ALERTS_ONLINE_DAYS => [35, 365],
        self::ALERTS_ARCHIVE_YEARS => [1, 3],
        self::CASES_YEARS => [2, 10],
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
    public static function set(string $key, mixed $value, User $actor, ?string $reason = null): bool
    {
        self::mustExist($key);
        if (! self::isValid($key, $value)) {
            throw new InvalidArgumentException("Wrong type or value for setting {$key}.");
        }

        return DB::transaction(function () use ($key, $value, $actor, $reason) {
            $setting = Setting::where('key', $key)->lockForUpdate()->first() ?? new Setting;
            $from = self::safe($key, $setting->value);
            if ($from === $value) {
                return false;
            }

            $setting->forceFill(['key' => $key, 'value' => $value, 'updated_by' => $actor->id])->save();
            DB::afterCommit(function () use ($key, $from, $value, $actor, $reason) {
                Cache::forget(self::CACHE_KEY);
                app(ActivityLogger::class)->log(AuditEvent::SETTINGS_UPDATED, null, [
                    'field' => $key, 'from' => $from, 'to' => $value, ...($reason === null ? [] : ['reason' => $reason]),
                ], $actor);
            });

            return true;
        });
    }

    /**
     * Several settings saved together or not at all, one log row per changed value.
     *
     * @param  array<string, mixed>  $values
     * @return int how many changed
     */
    public static function setMany(array $values, User $actor, string $reason): int
    {
        return DB::transaction(fn () => count(array_filter(
            array_map(fn (string $key) => self::set($key, $values[$key], $actor, $reason), array_keys($values))
        )));
    }

    private static function safe(string $key, mixed $value): mixed
    {
        return self::isValid($key, $value) ? $value : self::DEFAULTS[$key];
    }

    private static function isValid(string $key, mixed $value): bool
    {
        if (get_debug_type($value) !== get_debug_type(self::DEFAULTS[$key])) {
            return false;
        }
        [$min, $max] = self::LIMITS[$key] ?? [null, null];

        return $min === null || ($value >= $min && $value <= $max);
    }

    private static function mustExist(string $key): void
    {
        if (! array_key_exists($key, self::DEFAULTS)) {
            throw new InvalidArgumentException("Unknown setting {$key}.");
        }
    }
}
