<?php

namespace App\Http\Requests\Settings;

use App\Http\Requests\Rules\ReasonRules;
use App\Support\Settings;
use Illuminate\Foundation\Http\FormRequest;

/** Retention values within the NFR-7 limits (Settings::LIMITS) plus the reason for the change. */
class RetentionRequest extends FormRequest
{
    use ReasonRules;

    public const FIELDS = [
        'alerts_online_days' => Settings::ALERTS_ONLINE_DAYS,
        'alerts_archive_years' => Settings::ALERTS_ARCHIVE_YEARS,
        'cases_years' => Settings::CASES_YEARS,
    ];

    public function authorize(): bool
    {
        return true; // the route checks settings.manage
    }

    public function rules(): array
    {
        return [
            ...array_map(fn (string $key) => ['required', 'integer', 'between:'.implode(',', Settings::LIMITS[$key])], self::FIELDS),
            ...$this->reasonRules(),
        ];
    }

    public function attributes(): array
    {
        return [
            'alerts_online_days' => 'days online for alerts',
            'alerts_archive_years' => 'years archived for alerts',
            'cases_years' => 'years kept for cases',
        ];
    }

    /** @return array<string, int> setting key => value */
    public function settings(): array
    {
        $data = $this->validated();

        return array_combine(
            array_values(self::FIELDS),
            array_map(fn (string $field) => (int) $data[$field], array_keys(self::FIELDS))
        );
    }
}
