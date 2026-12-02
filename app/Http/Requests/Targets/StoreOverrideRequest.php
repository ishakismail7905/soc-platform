<?php

namespace App\Http\Requests\Targets;

use App\Enums\AlertSeverity;
use App\Http\Requests\Rules\ReasonRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** A per-client override (wireframe 13 "+ Add override"): an active client, a severity, the targets and a reason. */
class StoreOverrideRequest extends FormRequest
{
    use ReasonRules, TargetRules;

    public function authorize(): bool
    {
        return true; // the route checks targets.manage
    }

    public function rules(): array
    {
        return [
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->where('is_active', true)],
            'severity' => ['required', Rule::enum(AlertSeverity::class)],
            ...$this->pairRules(''),
            ...$this->reasonRules(),
        ];
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkPair($validator, '', 'this override')];
    }
}
