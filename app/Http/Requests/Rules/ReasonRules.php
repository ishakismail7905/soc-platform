<?php

namespace App\Http\Requests\Rules;

/** Every human change to rules or the whitelist carries a reason (5 to 500 characters), trimmed first. */
trait ReasonRules
{
    protected function prepareForValidation(): void
    {
        $this->merge(['reason' => trim((string) $this->input('reason'))]);
    }

    protected function reasonRules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:500']];
    }

    public function messages(): array
    {
        return $this->reasonMessages();
    }

    protected function reasonMessages(): array
    {
        return [
            'reason.required' => 'Give a reason for the change (5 to 500 characters). It is written to the activity log.',
            'reason.min' => 'Give a reason of at least 5 characters.',
            'reason.max' => 'Keep the reason to 500 characters or fewer.',
        ];
    }
}
