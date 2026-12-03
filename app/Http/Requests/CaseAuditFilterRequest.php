<?php

namespace App\Http\Requests;

use App\Models\Client;
use App\Support\AuditEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Filters on the case audit trail tab (wireframe 15). */
class CaseAuditFilterRequest extends FormRequest
{
    /** A refused filter goes back to the plain tab, not to whatever page came before (Sprint 2 F-2). */
    protected $redirectRoute = 'audit.cases';

    public function authorize(): bool
    {
        return true; // the route checks audit.view
    }

    public function rules(): array
    {
        return [
            // "CASE-12" or "12".
            'case' => ['nullable', 'string', 'max:30', 'regex:/^(CASE-)?[1-9][0-9]{0,17}$/i'],
            'event' => ['nullable', Rule::in(AuditEvent::caseTrail())],
            'client_id' => ['nullable', 'integer', Rule::in(Client::visibleTo($this->user())->pluck('id')->all())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    public function messages(): array
    {
        return ['case.regex' => 'Enter a case ID such as CASE-12.', 'client_id.in' => 'Choose a client from the list.'];
    }

    /** The case id from "CASE-12" or "12", or null. */
    public function caseId(): ?int
    {
        $value = $this->validated('case');

        return $value === null ? null : (int) preg_replace('/^CASE-/i', '', $value);
    }
}
