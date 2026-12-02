<?php

namespace App\Http\Requests\Targets;

use App\Http\Requests\Rules\ReasonRules;
use Illuminate\Foundation\Http\FormRequest;

/** Removing an override puts the client back on the default; the reason goes to the activity log. */
class RemoveOverrideRequest extends FormRequest
{
    use ReasonRules;

    public function authorize(): bool
    {
        return true; // the route checks targets.manage
    }

    public function rules(): array
    {
        return $this->reasonRules();
    }
}
