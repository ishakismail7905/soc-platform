<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An evidence file on a case (screenshots, log extracts; Section 3.5.3.2). The file sits on the
 * private disk under a random name; this row records who added it and its SHA-256.
 * Append-only like the notes (FR-10).
 */
class CaseEvidence extends Model
{
    const UPDATED_AT = null;

    protected $table = 'case_evidence';

    // Every column is decided by the case service (the path above all), so nothing is fillable.
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('case evidence is append-only'));
        static::deleting(fn () => throw new \LogicException('case evidence is append-only'));
    }

    public function incidentCase(): BelongsTo
    {
        return $this->belongsTo(IncidentCase::class, 'case_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
