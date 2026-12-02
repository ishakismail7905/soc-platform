<?php

namespace App\Models;

use App\Enums\AlertSeverity;
use App\Enums\IncidentStatus;
use App\Enums\RuleCode;
use App\Models\Concerns\ScopedToClient;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A group of related alerts of one client (FR-3, FR-5). Each incident has exactly one case.
 */
class Incident extends Model
{
    use HasFactory, ScopedToClient;

    // client_id, rule, severity, status and merged_into_id are set by the incident service.
    protected $fillable = ['title'];

    protected function casts(): array
    {
        return [
            'rule' => RuleCode::class,
            'severity' => AlertSeverity::class,
            'status' => IncidentStatus::class,
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    public function incidentCase(): HasOne
    {
        return $this->hasOne(IncidentCase::class);
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    /** The ID shown on wireframe 07. */
    public function reference(): string
    {
        return 'INC-'.$this->id;
    }
}
