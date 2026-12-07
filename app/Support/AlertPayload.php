<?php

namespace App\Support;

use App\Enums\AlertEventType;
use App\Enums\AlertSeverity;
use App\Enums\AssetType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The one set of rules every alert passes, whether it came through the API, a file,
 * a platform event or the simulator (FR-1: "invalid alerts must be rejected").
 * Fields not listed here stay in the raw payload only.
 */
final class AlertPayload
{
    /** Source-specific severity words mapped to the standard four (Section 3.5.3.1). */
    private const SEVERITY_MAP = [
        'info' => 'low', 'informational' => 'low', 'low' => 'low',
        'medium' => 'medium', 'moderate' => 'medium', 'warning' => 'medium',
        'high' => 'high', 'error' => 'high', 'severe' => 'high',
        'critical' => 'critical', 'emergency' => 'critical',
    ];

    /** Accepted shapes for detected_at. Without an offset the time is taken as MYT. */
    public const DATE_FORMATS = [
        'Y-m-d\\TH:i:sP', 'Y-m-d\\TH:i:s.vP', 'Y-m-d\\TH:i:s\\Z', 'Y-m-d\\TH:i:s.v\\Z',
        'Y-m-d\\TH:i:s', 'Y-m-d H:i:s',
    ];

    private const STRING_FIELDS = [
        'external_id', 'severity', 'title', 'description', 'event_type', 'category', 'asset',
        'asset_type', 'source_ip', 'destination_ip', 'username', 'detected_at', 'source_tool',
    ];

    /** The columns a checked alert may fill. */
    private const KEEP = [
        'external_id', 'severity', 'severity_reported', 'title', 'description', 'event_type', 'category',
        'asset', 'asset_type', 'source_ip', 'destination_ip', 'destination_port', 'username',
        'detected_at', 'detected_at_reported', 'source_tool',
    ];

    /**
     * Validate and normalise one alert.
     *
     * @return array{0: ?array, 1: array<string, string>} the clean data (null if invalid) and field => first error
     */
    public static function check(array $item, bool $fromFile = false): array
    {
        // Text that is not valid UTF-8 is refused before anything else looks at it.
        $errors = [];
        foreach (self::STRING_FIELDS as $field) {
            if (is_string($item[$field] ?? null) && ! mb_check_encoding($item[$field], 'UTF-8')) {
                $errors[$field] = "The {$field} field must be valid UTF-8 text.";
            }
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        // The "as reported" columns are always derived here, never taken from the payload.
        unset($item['severity_reported'], $item['detected_at_reported']);
        $item = self::normalise($item);

        $validator = Validator::make($item, self::rules($fromFile), self::messages());
        if ($validator->fails()) {
            return [null, array_map(fn (array $m) => $m[0], $validator->errors()->toArray())];
        }

        $data = array_intersect_key($item, array_flip(self::KEEP));
        // Converted to Malaysia time (FR-2: UTC+8). A time with no offset is taken as MYT.
        $data['detected_at'] = Carbon::parse($item['detected_at'], config('app.timezone'))
            ->setTimezone(config('app.timezone'));
        foreach (['description', 'category', 'asset_type', 'source_ip', 'destination_ip', 'destination_port', 'username', 'external_id'] as $optional) {
            if (($data[$optional] ?? '') === '') {
                $data[$optional] = null;
            }
        }

        // One spelling per address, or the whitelist and the same-IP rules would see two attackers (Sprint 3 F6).
        // The raw payload keeps what the source wrote.
        foreach (['source_ip', 'destination_ip'] as $field) {
            $data[$field] = $data[$field] === null ? null : IpRange::canonical($data[$field]);
        }

        return [$data, []];
    }

    /** Trim text, keep what the source said, and map severity to the standard four. */
    public static function normalise(array $item): array
    {
        foreach ($item as $key => $value) {
            if (is_string($value)) {
                $item[$key] = trim($value);
            }
        }

        if (is_string($item['severity'] ?? null)) {
            $item['severity_reported'] = mb_substr($item['severity'], 0, 20);
            $item['severity'] = self::SEVERITY_MAP[mb_strtolower($item['severity'])] ?? $item['severity'];
        }

        if (is_string($item['detected_at'] ?? null)) {
            $item['detected_at_reported'] = mb_substr($item['detected_at'], 0, 40);
        }

        return $item;
    }

    public static function rules(bool $fromFile = false): array
    {
        $rules = [
            'severity' => ['required', Rule::enum(AlertSeverity::class)],
            'title' => ['required', 'string', 'max:200'],
            'event_type' => ['required', Rule::enum(AlertEventType::class)],
            'asset' => ['required', 'string', 'max:255'],
            // ISO 8601 text only: a JSON number or 8/11/2026 (US or Malaysian order?) would be guessed wrongly.
            'detected_at' => ['required', 'string', 'date_format:'.implode(',', self::DATE_FORMATS),
                'before_or_equal:'.now()->addMinutes(5)->toIso8601String()],
            'external_id' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category' => ['nullable', 'string', 'max:50'],
            'asset_type' => ['nullable', Rule::enum(AssetType::class)],
            'source_ip' => ['nullable', 'ip'],
            'destination_ip' => ['nullable', 'ip'],
            'destination_port' => ['nullable', 'integer', 'between:1,65535'],
            'username' => ['nullable', 'string', 'max:255'],
        ];

        if ($fromFile) {
            $rules['source_tool'] = ['required', 'string', 'max:100'];
        }

        return $rules;
    }

    /** Messages name the rule, never the submitted value. */
    private static function messages(): array
    {
        $list = fn (string $enum) => implode(', ', array_column($enum::cases(), 'value'));

        return [
            'severity.enum' => 'The severity field must be one of '.$list(AlertSeverity::class).'.',
            'event_type.enum' => 'The event type field must be one of '.$list(AlertEventType::class).'.',
            'asset_type.enum' => 'The asset type field must be one of '.$list(AssetType::class).'.',
            'detected_at.before_or_equal' => 'The detected at field must not be in the future.',
            'detected_at.string' => 'The detected at field must be an ISO 8601 date and time, for example 2026-11-08T14:21:40+08:00.',
            'detected_at.date_format' => 'The detected at field must be an ISO 8601 date and time, for example 2026-11-08T14:21:40+08:00.',
        ];
    }
}
