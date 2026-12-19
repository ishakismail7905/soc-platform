<?php

namespace App\Support;

use App\Enums\AlertEventType;
use App\Enums\RuleCode;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\CorrelationRule;
use App\Models\Incident;
use App\Services\CorrelationEngine;

/**
 * The "Processing trace (Figure 3.26)" panel of wireframe 06: what happened to one alert,
 * step by step, rebuilt from what the alert records (rule, incident, whitelist entry, triage)
 * and the two audit rows that concern it (INCIDENT_CREATED, ALERT_FALSE_POSITIVE).
 */
final class ProcessingTrace
{
    /** @return list<array{0: string, 1: string}> [step, answer] */
    public static function for(Alert $alert): array
    {
        $steps = [
            match ($alert->channel->value) {
                'api' => ['API key valid and within rate limit?', 'Yes'],
                'upload' => ['Uploaded file accepted (CSV / JSON, IT Manager or Super Admin)?', 'Yes'],
                'system' => ['Platform security event from the internal source?', 'Yes'],
                default => ['Simulated alert from a registered source?', 'Yes'],
            },
            ['All required fields present and well-formed?', 'Yes'],
            ['Normalised to MYT, severity, client and asset', 'Done'],
        ];

        $entry = $alert->whitelistEntry;
        if ($entry !== null) {
            $steps[] = ['Source IP on whitelist?', "Yes → {$entry->cidr} ({$entry->label})"];
            $steps[] = ['Stored as Suppressed: no incident or case is opened', 'Suppressed'];

            return $steps;
        }
        $steps[] = ['Source IP on whitelist?', 'No'];
        $falsePositive = $alert->status === 'false_positive' ? self::falsePositiveLog($alert) : null;
        $rule = $alert->correlation_rule;

        // What actually happened: a rule that matched takes the alert into its incident (which has a case);
        // only with no rule match does the alert get an incident and case of its own (AUTO).
        $steps[] = ['Critical alert, or malware on a server?', match (true) {
            ! CorrelationEngine::needsCaseAtOnce($alert) => 'No',
            $rule === RuleCode::Auto && self::joinedAutoCase($alert) => 'Yes → joined the open auto-case for the same asset and event',
            $rule === RuleCode::Auto => 'Yes → case opened at once',
            $rule !== null => "Yes → rule {$rule->value} matched first; its incident and case cover it",
            default => 'Yes',
        }];

        $steps[] = ['Correlation rules R1–R4 applied: any rule matched?', match (true) {
            $rule === RuleCode::Auto => 'None (auto-case)',
            $rule !== null => $rule->value,
            $alert->status === 'false_positive' => 'None',
            default => 'None → stays New in the triage queue',
        }];

        if ($alert->event_type === AlertEventType::AuthSuccess) {
            $escalated = $rule === RuleCode::R2;
            $floor = $escalated ? CorrelationRule::where('code', RuleCode::R2->value)->first()?->escalate_to : null;
            $steps[] = ['R2 brute force followed by success from same IP?', $escalated ? 'Yes → raised to at least '.ucfirst($floor->value ?? 'high') : 'No'];
        }

        $incident = $alert->incident
            ?? (isset($falsePositive?->properties['incident_id']) ? Incident::find($falsePositive->properties['incident_id']) : null);

        if ($incident !== null) {
            $created = self::createdLog($incident);
            $opened = $created !== null && in_array($alert->id, $created->properties['alerts'] ?? [], true);
            $steps[] = ['Matching open incident exists?', $opened ? "No → opened {$incident->reference()}" : "Yes → {$incident->reference()}"];

            $case = $incident->incidentCase?->reference() ?? 'its case';
            if ($alert->incident_id === $incident->id) {
                $steps[] = ["Attached to {$case}; case is ".ucfirst($incident->severity->value).' (highest alert in the incident)', 'Linked'];
            } else {
                $steps[] = ["Was in {$incident->reference()} / {$case}; removed when marked false positive", 'Removed'];
            }

            if ($opened) {
                $steps[] = ['Audit trail entry written (INCIDENT_CREATED)', $created->occurred_at->format('H:i:s')];
            }
        }

        if ($falsePositive !== null) {
            $who = $falsePositive->user?->name ?? 'an analyst';
            $steps[] = ["Audit trail entry written (ALERT_FALSE_POSITIVE by {$who})", $falsePositive->occurred_at->format('d M H:i:s')];
        }

        return $steps;
    }

    /** An auto-case alert that is not among the alerts its incident was opened with joined it later. */
    private static function joinedAutoCase(Alert $alert): bool
    {
        $created = $alert->incident?->rule === RuleCode::Auto ? self::createdLog($alert->incident) : null;

        return $created !== null && ! in_array($alert->id, $created->properties['alerts'] ?? [], true);
    }

    private static function createdLog(Incident $incident): ?ActivityLog
    {
        return ActivityLog::where('event', AuditEvent::INCIDENT_CREATED)
            ->where('subject_type', $incident->getMorphClass())->where('subject_id', $incident->id)
            ->first();
    }

    private static function falsePositiveLog(Alert $alert): ?ActivityLog
    {
        return ActivityLog::with('user')->where('event', AuditEvent::ALERT_FALSE_POSITIVE)
            ->where('subject_type', $alert->getMorphClass())->where('subject_id', $alert->id)
            ->latest('id')->first();
    }
}
