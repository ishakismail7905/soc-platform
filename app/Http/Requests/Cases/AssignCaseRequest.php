<?php

namespace App\Http\Requests\Cases;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The assign control on a case row. Whether this person may take this case is checked by CaseService. */
class AssignCaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route checks cases.assign; the controller applies the case policy
    }

    public function rules(): array
    {
        return ['assignee_id' => ['required', 'integer', Rule::exists('users', 'id')]];
    }

    public function messages(): array
    {
        return ['assignee_id.*' => 'Choose an analyst from the list.'];
    }
}
