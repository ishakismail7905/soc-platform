<?php

namespace App\Http\Requests\Cases;

use App\Enums\AlertSeverity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** "Change severity" (wireframe 12, D-6): a severity and the reason for it. */
class ChangeSeverityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route checks cases.change_severity; the controller applies the case policy
    }

    public function rules(): array
    {
        return [
            'severity' => ['required', Rule::enum(AlertSeverity::class)],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'severity.*' => 'Choose a severity from the list.',
            'reason.required' => 'Give the reason for changing the severity.',
        ];
    }
}
