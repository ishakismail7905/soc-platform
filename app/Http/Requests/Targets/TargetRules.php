<?php

namespace App\Http\Requests\Targets;

use App\Enums\TargetUnit;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * One acknowledgement + resolution pair (FR-9). Each value is checked against its unit
 * (1-1440 minutes, 1-720 hours, 1-30 working days), and resolve must not come before
 * acknowledge when both are calendar time or both are working days. A mix of the two
 * (Medium: 4 hours / 3 working days) cannot be compared exactly, so it is allowed.
 */
trait TargetRules
{
    /** @return array<string, array<int, mixed>> */
    protected function pairRules(string $prefix): array
    {
        return [
            "{$prefix}ack_value" => ['required', 'integer', 'min:1'],
            "{$prefix}ack_unit" => ['required', Rule::enum(TargetUnit::class)],
            "{$prefix}resolve_value" => ['required', 'integer', 'min:1'],
            "{$prefix}resolve_unit" => ['required', Rule::enum(TargetUnit::class)],
        ];
    }

    protected function checkPair(Validator $validator, string $prefix, string $label): void
    {
        $units = [];
        foreach (['ack' => 'Acknowledge within', 'resolve' => 'Resolve within'] as $field => $name) {
            $value = $this->input("{$prefix}{$field}_value");
            $unit = TargetUnit::tryFrom((string) $this->input("{$prefix}{$field}_unit"));
            if ($unit === null || filter_var($value, FILTER_VALIDATE_INT) === false) {
                return; // the basic rules already report it
            }
            if ((int) $value > $unit->max()) {
                $validator->errors()->add("{$prefix}{$field}_value", "{$name} for {$label}: at most {$unit->max()} {$unit->label()}.");

                return;
            }
            $units[$field] = [(int) $value, $unit];
        }

        [$ackValue, $ackUnit] = $units['ack'];
        [$resolveValue, $resolveUnit] = $units['resolve'];
        $ack = $ackUnit->calendarMinutes($ackValue);
        $resolve = $resolveUnit->calendarMinutes($resolveValue);

        $tooSoon = match (true) {
            $ack !== null && $resolve !== null => $resolve < $ack,
            $ack === null && $resolve === null => $resolveValue < $ackValue,
            default => false,
        };
        if ($tooSoon) {
            $validator->errors()->add("{$prefix}resolve_value", "Resolve within for {$label} cannot be shorter than acknowledge within.");
        }
    }
}
