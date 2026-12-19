<?php

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rule;

class UpdateUserRequest extends StoreUserRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['email'] = ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')->ignore($this->route('user'))];

        // A deactivated client is accepted only if the user already has it, so saving never drops it silently.
        $assigned = $this->route('user')->clients()->pluck('clients.id')->all();
        $rules['client_ids.*'] = ['integer', 'distinct', Rule::exists('clients', 'id')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $assigned)))];

        return $rules;
    }
}
