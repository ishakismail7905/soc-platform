<?php

namespace App\Http\Requests\Incidents;

use App\Http\Requests\Rules\ReasonRules;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Split, move and merge on wireframe 07: "Reason (required, audited)". Split and move need the selected
 * alerts; move and merge need a target. The target id itself is checked by the controller's scoped lookup,
 * so a bad or foreign id gets the same 403 as a missing incident rather than a validation message.
 */
class IncidentChangeRequest extends FormRequest
{
    use ReasonRules;

    public function authorize(): bool
    {
        return true; // the route checks alerts.triage; the controller scopes both incidents
    }

    public function rules(): array
    {
        $rules = $this->reasonRules();

        if (! $this->routeIs('incidents.merge')) {
            $rules['alerts'] = ['required', 'array', 'max:500', function (string $attribute, mixed $value, Closure $fail) {
                foreach ($value as $id) {
                    if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                        $fail('Select one or more alerts of this incident.');

                        return;
                    }
                }
            }];
        }
        if (! $this->routeIs('incidents.split')) {
            $rules['target_id'] = ['required'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return $this->reasonMessages() + [
            'alerts.required' => 'Select one or more alerts of this incident.',
            'target_id.required' => 'Choose the target incident first.',
        ];
    }
}
