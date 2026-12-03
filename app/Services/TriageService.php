<?php

namespace App\Services;

use App\Enums\IncidentStatus;
use App\Models\Alert;
use App\Models\Incident;
use App\Models\User;
use App\Support\AuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Analyst triage on a single alert (FR-6 "Mark false positives", Table 3.7: SOC Analyst).
 * The caller has already checked alerts.triage and found the alert through Alert::visibleTo.
 */
class TriageService
{
    public function __construct(private IncidentService $incidents, private CaseService $cases) {}

    /**
     * The alert becomes a false positive and leaves its incident. The incident is recalculated
     * (highest remaining alert, R2 floor kept), or dismissed with its case when nothing is left.
     *
     * @return array{incident: ?Incident, dismissed: bool}
     */
    public function markFalsePositive(Alert $alert, string $reason, User $actor): array
    {
        $reason = trim($reason);
        $length = mb_strlen($reason);
        if ($length < 5 || $length > 500) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of 5 to 500 characters.']);
        }

        return DB::transaction(function () use ($alert, $reason, $actor) {
            // Same lock as the correlation engine, so a new alert cannot join the incident halfway through.
            $this->incidents->lockGroup($alert->client_id);
            $locked = Alert::whereKey($alert->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, ['false_positive', 'suppressed'], true)) {
                $what = $locked->status === 'suppressed' ? 'suppressed by the whitelist' : 'marked as a false positive';
                throw ValidationException::withMessages(['alert' => "{$locked->reference()} is already {$what}. Nothing was changed."]);
            }

            $incident = $locked->incident_id ? Incident::whereKey($locked->incident_id)->lockForUpdate()->first() : null;
            $before = $incident?->severity;
            // Review finding I-1: the case behind the alert keeps its status machine and its assignee.
            if ($incident !== null) {
                $this->cases->guardTriage($this->incidents->lockCase($incident), $actor, 'alert');
            }

            $locked->forceFill([
                'status' => 'false_positive',
                'incident_id' => null,
                'triage_reason' => $reason,
                'triaged_by' => $actor->id,
                'triaged_at' => now(),
            ])->save();
            $alert->setRawAttributes($locked->getAttributes(), true);

            $dismissed = false;
            if ($incident !== null && $incident->status === IncidentStatus::Open) {
                if ($incident->alerts()->where('status', 'linked')->exists()) {
                    $this->incidents->recalculate($incident, $actor);
                } else {
                    $this->incidents->dismiss($incident, $actor, ['alert' => $locked->reference(), 'reason' => $reason]);
                    $dismissed = true;
                }
            }

            $properties = ['client_id' => $locked->client_id, 'alert' => $locked->reference(), 'reason' => $reason];
            if ($incident !== null) {
                $properties += [
                    'incident' => $incident->reference(),
                    'incident_id' => $incident->id,
                    'case' => $incident->incidentCase?->reference(),
                    'severity' => ['from' => $before->value, 'to' => $incident->severity->value],
                    'dismissed' => $dismissed,
                ];
            }
            // After the commit, like every audit row written under the client lock (IncidentService::logAfterCommit).
            $this->incidents->logAfterCommit(AuditEvent::ALERT_FALSE_POSITIVE, $locked, $properties, $actor);

            return ['incident' => $incident, 'dismissed' => $dismissed];
        });
    }
}
