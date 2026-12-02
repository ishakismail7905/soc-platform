<?php

namespace App\Http\Requests\Cases;

use Illuminate\Foundation\Http\FormRequest;

/** "Client data involved?" Yes or No (wireframe 11). */
class ClientDataRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the controller applies the case policy (assignee only)
    }

    public function rules(): array
    {
        return ['client_data_involved' => ['required', 'in:0,1']];
    }

    public function messages(): array
    {
        return ['client_data_involved.*' => 'Choose Yes or No.'];
    }
}
