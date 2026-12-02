<?php

namespace App\Http\Requests;

use App\Enums\AlertSeverity;
use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AlertFilterRequest extends FormRequest
{
    /** A refused filter goes back to the plain queue, not to whatever page came before. */
    protected $redirectRoute = 'alerts.index';

    public const PERIODS = ['24h' => 24, '7d' => 24 * 7, '30d' => 24 * 30, 'all' => null];

    public function authorize(): bool
    {
        return true; // the route checks alerts.view
    }

    public function rules(): array
    {
        return [
            'tab' => ['nullable', Rule::in(['all', 'new', 'suppressed', 'false_positive'])],
            'q' => ['nullable', 'string', 'max:100'],
            // Only clients this user may see: a filter cannot become a way round FR-14.
            'client_id' => ['nullable', 'integer', Rule::in(Client::visibleTo($this->user())->pluck('id')->all())],
            'severity' => ['nullable', Rule::enum(AlertSeverity::class)],
            'status' => ['nullable', Rule::in(['new', 'suppressed', 'false_positive', 'linked'])],
            'source_tool' => ['nullable', 'string', 'max:100'],
            'period' => ['nullable', Rule::in(array_keys(self::PERIODS))],
        ];
    }

    public function messages(): array
    {
        return ['client_id.in' => 'Choose one of your clients.'];
    }
}
