<?php

namespace App\Services;

use App\Enums\RuleCode;
use App\Models\CorrelationRule;
use App\Models\User;
use App\Support\AuditEvent;
use Illuminate\Support\Facades\DB;

/**
 * Tuning rules R1 to R4 (FR-4, wireframe 08). A rule change alters what the SOC sees,
 * so each one is written to the activity log as RULE_UPDATE with the reason and every
 * changed field as {from, to}. Saving the same values again changes and logs nothing.
 */
class CorrelationRuleService
{
    public function __construct(private ActivityLogger $logger) {}

    /**
     * @param  array{threshold: int|string, window_minutes: int|string, escalate_to?: string|null}  $data
     * @return array<string, array{from: mixed, to: mixed}> the fields that changed
     */
    public function update(CorrelationRule $rule, array $data, string $reason, User $actor): array
    {
        $wanted = [
            'threshold' => (int) $data['threshold'],
            'window_minutes' => (int) $data['window_minutes'],
        ];
        // Only brute force has an escalation level ("raised to at least High", FR-5).
        if ($rule->code === RuleCode::R2) {
            $wanted['escalate_to'] = $data['escalate_to'];
        }

        return $this->apply($rule, $wanted, $reason, $actor);
    }

    /** Turn a rule on or off. The form sends the state it wants, so a double click cannot flip it back. */
    public function setEnabled(CorrelationRule $rule, bool $enabled, string $reason, User $actor): array
    {
        return $this->apply($rule, ['enabled' => $enabled], $reason, $actor);
    }

    private function apply(CorrelationRule $rule, array $wanted, string $reason, User $actor): array
    {
        return DB::transaction(function () use ($rule, $wanted, $reason, $actor) {
            $locked = CorrelationRule::whereKey($rule->id)->lockForUpdate()->firstOrFail();

            $changes = [];
            foreach ($wanted as $field => $to) {
                $from = $this->plain($locked->{$field});
                if ($from !== $to) {
                    $changes[$field] = ['from' => $from, 'to' => $to];
                }
            }
            if ($changes === []) {
                return [];
            }

            $locked->fill(array_map(fn ($c) => $c['to'], $changes));
            $locked->forceFill(['updated_by' => $actor->id])->save();
            $rule->setRawAttributes($locked->getAttributes(), true);

            $this->logger->log(AuditEvent::RULE_UPDATE, $locked, [
                'rule' => $locked->code->value,
                ...$changes,
                'reason' => trim($reason),
            ], $actor);

            return $changes;
        });
    }

    private function plain(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }
}
