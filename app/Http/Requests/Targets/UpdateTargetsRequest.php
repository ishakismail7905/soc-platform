<?php

namespace App\Http\Requests\Targets;

use App\Enums\AlertSeverity;
use App\Http\Requests\Rules\ReasonRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** The four default targets (wireframe 13 "Save targets") plus the reason for the change. */
class UpdateTargetsRequest extends FormRequest
{
    use ReasonRules, TargetRules;

    public function authorize(): bool
    {
        return true; // the route checks targets.manage
    }

    public function rules(): array
    {
        $rules = ['targets' => ['required', 'array:'.implode(',', array_column(AlertSeverity::cases(), 'value'))]];
        foreach (AlertSeverity::cases() as $severity) {
            $rules["targets.{$severity->value}"] = ['required', 'array'];
            $rules += $this->pairRules("targets.{$severity->value}.");
        }

        return [...$rules, ...$this->reasonRules()];
    }

    /** Names for the messages: "Critical acknowledge time", not "targets.critical.ack value". */
    public function attributes(): array
    {
        $names = [];
        foreach (AlertSeverity::cases() as $severity) {
            $name = ucfirst($severity->value);
            $names["targets.{$severity->value}"] = "{$name} targets";
            foreach (['ack' => 'acknowledge', 'resolve' => 'resolve'] as $field => $action) {
                $names["targets.{$severity->value}.{$field}_value"] = "{$name} {$action} time";
                $names["targets.{$severity->value}.{$field}_unit"] = "{$name} {$action} unit";
            }
        }

        return $names;
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            foreach (AlertSeverity::cases() as $severity) {
                $this->checkPair($validator, "targets.{$severity->value}.", $severity->label());
            }
        }];
    }
}
