<?php

namespace App\Http\Requests\Rules;

use App\Enums\AlertSeverity;
use App\Enums\RuleCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Threshold 2-100 (brute force at least 3), window 1-1440 minutes, escalation High or Critical (R2 only). */
class UpdateRuleRequest extends FormRequest
{
    use ReasonRules;

    public function authorize(): bool
    {
        return true; // the route checks rules.manage
    }

    public function rules(): array
    {
        $isBruteForce = $this->route('code') === RuleCode::R2->value;

        return [
            'threshold' => ['required', 'integer', 'min:'.($isBruteForce ? 3 : 2), 'max:100'],
            'window_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            // FR-5: brute force followed by a success is raised to "at least High".
            'escalate_to' => $isBruteForce
                ? ['required', Rule::in([AlertSeverity::High->value, AlertSeverity::Critical->value])]
                : ['exclude'],
            ...$this->reasonRules(),
        ];
    }
}
