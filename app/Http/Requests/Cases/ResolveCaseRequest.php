<?php

namespace App\Http\Requests\Cases;

use Illuminate\Foundation\Http\FormRequest;

/** "Resolve case (all fields required)", Figure 3.27: root cause, resolution summary, lessons learned. */
class ResolveCaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the controller applies the case policy (assignee only)
    }

    public function rules(): array
    {
        return [
            'root_cause' => ['required', 'string', 'max:5000'],
            'resolution_summary' => ['required', 'string', 'max:5000'],
            'lessons_learned' => ['required', 'string', 'max:5000'],
        ];
    }

    public function messages(): array
    {
        return [
            'root_cause.required' => 'Give the root cause.',
            'resolution_summary.required' => 'Give the resolution summary.',
            'lessons_learned.required' => 'Give the lessons learned.',
        ];
    }
}
