<?php

namespace App\Models;

use App\Enums\AlertSeverity;
use App\Enums\CaseNoteKind;
use App\Enums\CaseStatus;
use App\Enums\TargetFlag;
use App\Enums\TargetUnit;
use App\Models\Concerns\ScopedToClient;
use App\Services\TargetCalculator;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The case opened with an incident (FR-5). Named IncidentCase because "case" is a PHP keyword.
 * Sprint 4 adds the full record (FR-7): assignment, statuses, resolution, the client-data flags
 * and the response-target due times. Changes go through the case service only.
 */
class IncidentCase extends Model
{
    use HasFactory, ScopedToClient;

    protected $table = 'cases';

    // Every column is set by the incident or case service, never from a form in bulk.
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'severity' => AlertSeverity::class,
            'status' => CaseStatus::class,
            'opened_at' => 'datetime',
            'timers_started_at' => 'datetime',
            'assigned_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'client_data_involved' => 'boolean',
            'client_notified_at' => 'datetime',
            'severity_manual' => 'boolean',
            'ack_due_at' => 'datetime',
            'ack_unit' => TargetUnit::class,
            'resolve_due_at' => 'datetime',
            'resolve_unit' => TargetUnit::class,
            'ack_flag' => TargetFlag::class,
            'resolve_flag' => TargetFlag::class,
            'reopened_count' => 'integer',
        ];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function clientNotifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_notified_by');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(CaseNote::class, 'case_id');
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(CaseEvidence::class, 'case_id');
    }

    /** Written by the client's own viewers in the portal (D-3). */
    public function clientComments(): HasMany
    {
        return $this->hasMany(CaseComment::class, 'case_id');
    }

    /** When the response-target timers started: the open time, or the last reopen (D-5). */
    public function timerStart(): Carbon
    {
        return $this->timers_started_at ?? $this->opened_at;
    }

    /**
     * The target's state right now, worked out from the times. The stored flags are only as fresh as the
     * last monitor run, so a document must not print them. Null: no target, or the case ended without
     * finishing it (merged, dismissed).
     */
    public function liveAckFlag(): ?TargetFlag
    {
        return $this->liveFlag($this->ack_due_at, $this->ack_unit, $this->acknowledged_at);
    }

    public function liveResolveFlag(): ?TargetFlag
    {
        return $this->liveFlag($this->resolve_due_at, $this->resolve_unit, $this->resolved_at);
    }

    private function liveFlag(?Carbon $due, ?TargetUnit $unit, ?Carbon $doneAt): ?TargetFlag
    {
        if ($due === null) {
            return null;
        }
        if ($doneAt !== null) {
            return $doneAt->lessThanOrEqualTo($due) ? TargetFlag::Met : TargetFlag::Breached;
        }
        if (in_array($this->status, [CaseStatus::Merged, CaseStatus::Dismissed], true)) {
            return null;
        }
        if (now()->greaterThanOrEqualTo($due)) {
            return TargetFlag::Breached;
        }
        $used = app(TargetCalculator::class)->usedPercent($this->timerStart(), $due, now(), $unit ?? TargetUnit::Minutes);

        return $used >= (float) config('soc.targets.near_percent') ? TargetFlag::Near : TargetFlag::None;
    }

    /**
     * Most urgent first: the running target that is due soonest (or overdue longest), then severity.
     * Cases without a running target follow. Used by Incident Cases, My Cases and My Workspace.
     */
    #[Scope]
    protected function mostUrgentFirst(Builder $query): void
    {
        $running = "cases.status in ('open', 'in_progress')";
        $due = "case when cases.status = 'open' and cases.acknowledged_at is null then cases.ack_due_at when {$running} then cases.resolve_due_at end";

        $query->orderByRaw("case when {$running} then 0 else 1 end")
            ->orderByRaw("({$due}) is null")
            ->orderByRaw($due)
            ->orderByRaw("case when {$running} then field(cases.severity, 'critical', 'high', 'medium', 'low') end");
    }

    /**
     * new_alerts_count: alerts that joined since the case was acknowledged or last noted on, so the analyst sees
     * them although no new timer starts. Writing a note or action clears it; the manager's return comment does not.
     */
    #[Scope]
    protected function withNewAlertsCount(Builder $query): void
    {
        $lastWorked = CaseNote::selectRaw('max(case_notes.created_at)')->whereColumn('case_notes.case_id', 'cases.id')
            ->where('case_notes.kind', '!=', CaseNoteKind::ReturnComment->value);

        $query->addSelect(['new_alerts_count' => Alert::selectRaw('count(*)')
            ->whereColumn('alerts.incident_id', 'cases.incident_id')->where('alerts.status', 'linked')
            ->whereColumn('alerts.received_at', '>', 'cases.acknowledged_at')
            ->whereRaw("alerts.received_at > coalesce(({$lastWorked->toSql()}), cases.acknowledged_at)", $lastWorked->getBindings())]);
    }

    public function reference(): string
    {
        return 'CASE-'.$this->id;
    }
}
