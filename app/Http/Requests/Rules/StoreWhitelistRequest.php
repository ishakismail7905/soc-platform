<?php

namespace App\Http\Requests\Rules;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * A new whitelist entry. The range itself (valid, not broader than /16 or /48) is
 * checked by WhitelistService, which returns its own form errors under "cidr".
 */
class StoreWhitelistRequest extends FormRequest
{
    use ReasonRules {
        prepareForValidation as trimReason;
    }

    public function authorize(): bool
    {
        return true; // the route checks rules.manage
    }

    protected function prepareForValidation(): void
    {
        $this->trimReason();
        $this->merge([
            'cidr' => trim((string) $this->input('cidr')),
            'label' => trim((string) $this->input('label')),
        ]);
    }

    public function rules(): array
    {
        return [
            'cidr' => ['required', 'string', 'max:49'],
            'label' => ['required', 'string', 'min:1', 'max:100'],
            // Empty = all clients. Otherwise an existing, active client.
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('is_active', true)],
            // A date; the entry stops working at the end of that day (MYT).
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            ...$this->reasonRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'client_id.exists' => 'Choose an active client, or All clients.',
            'expires_at.after_or_equal' => 'The expiry date cannot be in the past.',
            ...$this->reasonMessages(),
        ];
    }

    /** @return array{cidr: string, label: string, client_id: ?int, expires_at: ?Carbon, reason: string} */
    public function entry(): array
    {
        $data = $this->validated();

        return [
            'cidr' => $data['cidr'],
            'label' => $data['label'],
            'client_id' => isset($data['client_id']) ? (int) $data['client_id'] : null,
            'expires_at' => isset($data['expires_at']) ? Carbon::createFromFormat('Y-m-d', $data['expires_at'])->endOfDay() : null,
            'reason' => $data['reason'],
        ];
    }
}
