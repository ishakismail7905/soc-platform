<?php

namespace App\Http\Requests\Cases;

use Illuminate\Foundation\Http\FormRequest;

/** "No, return to analyst" (wireframe 12): the comment for the analyst is required. */
class ReturnCaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route checks cases.close; the controller applies the case policy
    }

    public function rules(): array
    {
        return ['comment' => ['required', 'string', 'max:5000']];
    }

    public function messages(): array
    {
        return ['comment.required' => 'Write a comment for the analyst when returning a case.'];
    }
}
