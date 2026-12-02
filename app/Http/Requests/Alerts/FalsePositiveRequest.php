<?php

namespace App\Http\Requests\Alerts;

use App\Http\Requests\Rules\ReasonRules;
use Illuminate\Foundation\Http\FormRequest;

/** Marking a false positive always carries a reason (wireframe 06: "required for false positive"). */
class FalsePositiveRequest extends FormRequest
{
    use ReasonRules;

    public function authorize(): bool
    {
        return true; // the route checks alerts.triage; the controller scopes the alert
    }

    public function rules(): array
    {
        return $this->reasonRules();
    }
}
