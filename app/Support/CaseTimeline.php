<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\CaseEvidence;
use App\Models\CaseNote;
use App\Models\Incident;
use App\Models\IncidentCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The investigation timeline (wireframe 11) and the case audit trail tab (FR-7, FR-10).
 *
 * The timeline merges the notes, the evidence files and the activity-log rows about the case
 * (CASE_*, and later TARGET_*) and its incident (INCIDENT_*, ALERTS_MOVED), newest first. The
 * "note added" and "evidence added" log rows are left out of the timeline because the note or
 * file itself is shown, and so are a client's views of the case (SENSITIVE_VIEW), which are not
 * investigation steps; they stay in the audit trail: the hash-chained rows of the case and its incident.
 */
final class CaseTimeline
{
    /** @return Collection<int, array{at: Carbon, text: string, who: string}> */
    public static function for(IncidentCase $case): Collection
    {
        $entries = collect();

        foreach ($case->notes()->with('user:id,name')->get() as $note) {
            /** @var CaseNote $note */
            $entries->push(self::entry($note->created_at, $note->kind->label().': '.$note->body, $note->user?->name, 0));
        }
        foreach ($case->evidence()->with('user:id,name')->get() as $file) {
            /** @var CaseEvidence $file */
            $entries->push(self::entry($file->created_at, 'Evidence attached: '.$file->original_name, $file->user?->name, 0));
        }

        $logs = ActivityLog::with('user:id,name')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('subject_type', $case->getMorphClass())->where('subject_id', $case->id)
                    ->whereNotIn('event', [AuditEvent::CASE_NOTE_ADDED, AuditEvent::CASE_EVIDENCE_ADDED, AuditEvent::SENSITIVE_VIEW]))
                ->orWhere(fn ($q) => $q->where('subject_type', (new Incident)->getMorphClass())->where('subject_id', $case->incident_id)))
            ->get();
        foreach ($logs as $log) {
            $entries->push(self::entry($log->occurred_at, self::describe($log), $log->user?->name, $log->id));
        }

        // A case opened by a split has no INCIDENT_CREATED row of its own.
        if (! $logs->contains('event', AuditEvent::INCIDENT_CREATED)) {
            $entries->push(self::entry($case->opened_at, 'Case opened', null, -1));
        }

        return $entries->sortBy([['at', 'desc'], ['seq', 'desc']])->values();
    }

    /** @return Collection<int, ActivityLog> oldest first */
    public static function auditTrail(IncidentCase $case): Collection
    {
        return self::auditRows($case)->with('user:id,name')->orderBy('id')->get();
    }

    /**
     * The audit rows of the case and of its incident, where split, move and merge reasons are logged.
     * Those rows belong to the incident the alerts left, so the receiving side is found by name. Also the CSV extract.
     */
    public static function auditRows(IncidentCase $case): Builder
    {
        return ActivityLog::where(fn ($q) => $q
            ->where(fn ($q) => $q->where('subject_type', $case->getMorphClass())->where('subject_id', $case->id))
            ->orWhere(fn ($q) => $q->where('subject_type', (new Incident)->getMorphClass())->where('subject_id', $case->incident_id))
            ->orWhere(fn ($q) => $q->whereIn('event', [AuditEvent::INCIDENT_SPLIT, AuditEvent::ALERTS_MOVED, AuditEvent::INCIDENT_MERGED])
                ->where('properties->incident->to', $case->incident->reference())));
    }

    private static function entry(Carbon $at, string $text, ?string $who, int $seq): array
    {
        return ['at' => $at, 'text' => $text, 'who' => $who ?? 'System', 'seq' => $seq];
    }

    private static function describe(ActivityLog $log): string
    {
        $p = $log->properties ?? [];

        return match ($log->event) {
            AuditEvent::INCIDENT_CREATED => 'Case opened; '
                .collect($p['alerts'] ?? [])->map(fn ($id) => 'ALR-'.$id)->join(', ').' linked; severity '
                .ucfirst((string) ($p['severity'] ?? '')),
            AuditEvent::CASE_ASSIGN => ($p['assigned_to']['from'] ?? null)
                ? "Reassigned from {$p['assigned_to']['from']} to {$p['assigned_to']['to']} by ".($log->user?->name ?? 'System')
                : 'Assigned to '.($p['assigned_to']['to'] ?? '?').' by '.($log->user?->name ?? 'System'),
            AuditEvent::CASE_ACKNOWLEDGED => 'Acknowledged; status Open → In Progress'
                .(($p['ack_flag'] ?? null) === 'breached' ? ' (after the acknowledgement target)' : ''),
            AuditEvent::CASE_CLIENT_DATA_FLAGGED => 'Client data involved: '.(($p['client_data_involved']['to'] ?? false) ? 'Yes' : 'No'),
            AuditEvent::CASE_RESOLVED => 'Resolved; status In Progress → Resolved',
            AuditEvent::CASE_RETURNED => 'Returned to the analyst; status Resolved → In Progress',
            AuditEvent::CASE_CLOSED => 'Resolution accepted; status Resolved → Closed',
            AuditEvent::CASE_REOPENED => 'Reopened; status Closed → Open, assignment cleared, fresh response targets',
            AuditEvent::CASE_SEVERITY_CHANGED => 'Severity '.ucfirst((string) ($p['severity']['from'] ?? '')).' → '
                .ucfirst((string) ($p['severity']['to'] ?? '')).' ('.($p['reason'] ?? (($p['caused_by'] ?? null) === 'triage' ? 'recalculated after triage' : 'set by correlation')).')',
            AuditEvent::CASE_CLIENT_NOTIFIED => 'Client notified: '.($p['client_notified_at']['to'] ?? '—'),
            AuditEvent::CASE_CLIENT_SUMMARY_CHANGED => 'Client summary '.(($p['client_summary']['to'] ?? null) === null
                ? 'set back to the default wording' : 'changed to: '.$p['client_summary']['to']),
            AuditEvent::CASE_CLIENT_COMMENT => 'Client comment received',
            AuditEvent::REPORT_GENERATED => 'Incident report generated (PDF)',
            default => ucfirst(strtolower(str_replace('_', ' ', $log->event))).': '.AuditDetail::summarise($log),
        };
    }
}
