<?php

namespace App\Http\Requests\Settings;

use App\Http\Requests\Rules\ReasonRules;
use Illuminate\Foundation\Http\FormRequest;

/** The form sends the state it wants (1 = on, 0 = off), so a double-submitted form cannot flip it back. */
class PortalRequest extends FormRequest
{
    use ReasonRules;

    protected $errorBag = 'portal';

    public function authorize(): bool
    {
        return true; // the route checks settings.manage
    }

    public function rules(): array
    {
        return ['comments_enabled' => ['required', 'in:0,1'], ...$this->reasonRules()];
    }
}
