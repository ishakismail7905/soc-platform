<?php

namespace App\Http\Requests\Rules;

use Illuminate\Foundation\Http\FormRequest;

/** The form sends the state it wants (1 = on, 0 = off), so a double-submitted form cannot flip it back. */
class ToggleRuleRequest extends FormRequest
{
    use ReasonRules;

    protected $errorBag = 'toggle';

    public function authorize(): bool
    {
        return true; // the route checks rules.manage
    }

    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            ...$this->reasonRules(),
        ];
    }
}
