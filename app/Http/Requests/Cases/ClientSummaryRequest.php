<?php

namespace App\Http\Requests\Cases;

use Illuminate\Foundation\Http\FormRequest;

/** The client-facing wording of a case (D-1). Empty brings the neutral default back. */
class ClientSummaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the controller applies the case policy (assignee or IT Manager)
    }

    public function rules(): array
    {
        return ['client_summary' => ['present', 'nullable', 'string', 'max:300']];
    }
}
