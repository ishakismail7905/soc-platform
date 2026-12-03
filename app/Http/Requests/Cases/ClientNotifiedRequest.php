<?php

namespace App\Http\Requests\Cases;

use Illuminate\Foundation\Http\FormRequest;

/** "Client notified: Yes · date and time" (wireframe 12). The time is entered in MYT. */
class ClientNotifiedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route checks cases.close; the controller applies the case policy
    }

    public function rules(): array
    {
        return ['notified_at' => ['required', 'date_format:Y-m-d\TH:i']];
    }

    public function messages(): array
    {
        return ['notified_at.*' => 'Enter the date and time the client was notified.'];
    }
}
