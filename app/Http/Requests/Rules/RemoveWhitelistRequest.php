<?php

namespace App\Http\Requests\Rules;

use Illuminate\Foundation\Http\FormRequest;

class RemoveWhitelistRequest extends FormRequest
{
    use ReasonRules;

    protected $errorBag = 'remove';

    public function authorize(): bool
    {
        return true; // the route checks rules.manage
    }

    public function rules(): array
    {
        return $this->reasonRules();
    }
}
