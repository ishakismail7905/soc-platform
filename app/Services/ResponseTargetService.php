<?php

namespace App\Services;

use App\Enums\AlertSeverity;
use App\Enums\TargetUnit;
use App\Models\Client;
use App\Models\ResponseTarget;
use App\Models\User;
use App\Support\AuditEvent;
use Illuminate\Support\Facades\DB;

/**
 * Changes to response targets (FR-9, wireframe 13). Every change needs a reason and is written
 * to the activity log as TARGETS_UPDATED with {severity or "client / severity": {ack|resolve:
 * {from, to}}}. Targets apply to new cases only: nothing here touches an existing case.
 */
class ResponseTargetService
{
    private const FIELDS = ['ack', 'resolve'];

    public function __construct(private ActivityLogger $logger) {}

    /**
     * @param  array<string, array{ack_value: int|string, ack_unit: string, resolve_value: int|string, resolve_unit: string}>  $targets  keyed by severity
     * @return array<string, array<string, array{from: string, to: string}>> what changed
     */
    public function updateDefaults(array $targets, string $reason, User $actor): array
    {
        return DB::transaction(function () use ($targets, $reason, $actor) {
            $rows = ResponseTarget::whereNull('client_id')->lockForUpdate()->get()->keyBy(fn ($t) => $t->severity->value);

            $changes = [];
            foreach (AlertSeverity::cases() as $severity) {
                $row = $rows[$severity->value] ?? null;
                $wanted = $targets[$severity->value] ?? null;
                if ($row === null || $wanted === null) {
                    continue;
                }
                $diff = $this->diff($row, $this->normalise($wanted));
                if ($diff !== []) {
                    $changes[$severity->value] = $diff;
                    $row->fill($this->normalise($wanted));
                    $row->forceFill(['updated_by' => $actor->id])->save();
                }
            }

            if ($changes !== []) {
                $this->logger->log(AuditEvent::TARGETS_UPDATED, null, [
                    'action' => 'defaults_updated',
                    'changes' => $changes,
                    'reason' => trim($reason),
                ], $actor);
            }

            return $changes;
        });
    }

    /**
     * Add a client's override for one severity, or replace the one it already has.
     *
     * @param  array{ack_value: int|string, ack_unit: string, resolve_value: int|string, resolve_unit: string}  $values
     */
    public function saveOverride(Client $client, AlertSeverity $severity, array $values, string $reason, User $actor): ResponseTarget
    {
        return DB::transaction(function () use ($client, $severity, $values, $reason, $actor) {
            $wanted = $this->normalise($values);
            $existing = ResponseTarget::where('client_id', $client->id)->where('severity', $severity->value)->lockForUpdate()->first();

            $changes = $existing
                ? $this->diff($existing, $wanted)
                : $this->diff(null, $wanted);

            $target = $existing ?? new ResponseTarget;
            $target->fill([...$wanted, 'reason' => trim($reason)]);
            $target->forceFill(['client_id' => $client->id, 'severity' => $severity, 'updated_by' => $actor->id])->save();

            $this->logger->log(AuditEvent::TARGETS_UPDATED, $target, [
                'action' => $existing ? 'override_updated' : 'override_added',
                'client_id' => $client->id,
                'changes' => [$client->name.' / '.$severity->value => $changes],
                'reason' => trim($reason),
            ], $actor);

            return $target;
        });
    }

    /** The client goes back to the default for that severity. The log keeps the old values. */
    public function removeOverride(ResponseTarget $override, string $reason, User $actor): void
    {
        DB::transaction(function () use ($override, $reason, $actor) {
            $locked = ResponseTarget::whereKey($override->id)->whereNotNull('client_id')->lockForUpdate()->firstOrFail();
            $client = $locked->client;

            $changes = [];
            foreach (self::FIELDS as $field) {
                $changes[$field] = ['from' => $this->describe($locked, $field), 'to' => 'default'];
            }

            $this->logger->log(AuditEvent::TARGETS_UPDATED, $locked, [
                'action' => 'override_removed',
                'client_id' => $locked->client_id,
                'changes' => [$client->name.' / '.$locked->severity->value => $changes],
                'reason' => trim($reason),
            ], $actor);

            $locked->delete();
        });
    }

    /** @return array{ack_value: int, ack_unit: TargetUnit, resolve_value: int, resolve_unit: TargetUnit} */
    private function normalise(array $values): array
    {
        return [
            'ack_value' => (int) $values['ack_value'],
            'ack_unit' => TargetUnit::from($values['ack_unit']),
            'resolve_value' => (int) $values['resolve_value'],
            'resolve_unit' => TargetUnit::from($values['resolve_unit']),
        ];
    }

    /** @return array<string, array{from: string, to: string}> */
    private function diff(?ResponseTarget $current, array $wanted): array
    {
        $changes = [];
        foreach (self::FIELDS as $field) {
            $from = $current ? $this->describe($current, $field) : 'default';
            $to = $wanted["{$field}_unit"]->format($wanted["{$field}_value"]);
            if ($from !== $to) {
                $changes[$field] = ['from' => $from, 'to' => $to];
            }
        }

        return $changes;
    }

    private function describe(ResponseTarget $target, string $field): string
    {
        return $target->{"{$field}_unit"}->format($target->{"{$field}_value"});
    }
}
