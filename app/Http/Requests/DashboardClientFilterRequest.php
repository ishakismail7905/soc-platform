<?php

namespace App\Http\Requests;

use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The "Client: All" chip in the top bar (D-6). Empty = all clients. */
class DashboardClientFilterRequest extends FormRequest
{
    /** Only roles that see every client get the chip; for the others it would mean nothing (403, logged). */
    public function authorize(): bool
    {
        return $this->user()->role?->seesAllClients() ?? false;
    }

    public function rules(): array
    {
        return [
            // Only clients this user may see: the filter narrows, it can never widen (FR-14).
            'client_id' => ['nullable', 'integer', Rule::in(Client::visibleTo($this->user())->pluck('id')->all())],
        ];
    }

    public function messages(): array
    {
        return ['client_id.integer' => 'Choose one of your clients.', 'client_id.in' => 'Choose one of your clients.'];
    }
}
