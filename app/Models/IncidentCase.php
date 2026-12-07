<?php

namespace App\Models;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\TargetFlag;
use App\Enums\TargetUnit;
use App\Models\Concerns\ScopedToClient;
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

    public function reference(): string
    {
        return 'CASE-'.$this->id;
    }
}
