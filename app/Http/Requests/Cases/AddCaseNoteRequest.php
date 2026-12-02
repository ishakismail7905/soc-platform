<?php

namespace App\Http\Requests\Cases;

use Illuminate\Foundation\Http\FormRequest;

/** "Add note or action taken" (wireframe 11). The return comment is the IT Manager's, never typed here. */
class AddCaseNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the controller applies the case policy (assignee only)
    }

    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:note,action'],
            'body' => ['required', 'string', 'max:5000'],
        ];
    }

    public function messages(): array
    {
        return ['body.required' => 'Write the note or the action taken.'];
    }
}
