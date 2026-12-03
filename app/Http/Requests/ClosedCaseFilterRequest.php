<?php

namespace App\Http\Requests;

use App\Enums\AlertSeverity;
use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Filters on Closed Cases (wireframe 21). The selected case (?case=) is checked by the controller's scoped lookup. */
class ClosedCaseFilterRequest extends FormRequest
{
    protected $redirectRoute = 'cases.closed';

    /** Closed within: the wireframe's default is the last 90 days. */
    public const PERIODS = ['30' => 'Closed: last 30 days', '90' => 'Closed: last 90 days', '365' => 'Closed: last 12 months', 'all' => 'Closed: any time'];

    public const TARGETS = ['met' => 'Targets met', 'breached' => 'A target breached'];

    public function authorize(): bool
    {
        return true; // the route checks cases.view_closed
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'closed' => ['nullable', Rule::in(array_keys(self::PERIODS))],
            'client_id' => ['nullable', 'integer', Rule::in(Client::visibleTo($this->user())->pluck('id')->all())],
            'severity' => ['nullable', Rule::enum(AlertSeverity::class)],
            'target' => ['nullable', Rule::in(array_keys(self::TARGETS))],
        ];
    }

    public function messages(): array
    {
        return ['client_id.in' => 'Choose a client from the list.'];
    }
}
