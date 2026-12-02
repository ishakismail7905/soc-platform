<?php

namespace App\Http\Requests\Admin;

use App\Enums\SourceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AlertSourceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('sources.manage');
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['name' => trim((string) $this->input('name'))]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            // Every key belongs to one active client, so every alert it sends inherits that client (FR-14).
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->where('is_active', true)],
            // The internal SOC platform type is not on offer.
            'type' => ['required', Rule::in(array_map(fn (SourceType $t) => $t->value, SourceType::registrable()))],
        ];
    }

    public function messages(): array
    {
        return ['client_id.exists' => 'Choose an active client.'];
    }
}
