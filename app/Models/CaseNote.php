<?php

namespace App\Models;

use App\Enums\CaseNoteKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A note, action or return comment on a case (FR-7). Append-only: the database triggers
 * refuse UPDATE and DELETE, and the model refuses them first (FR-10).
 */
class CaseNote extends Model
{
    const UPDATED_AT = null;

    // case_id, user_id and kind are set by the case service.
    protected $fillable = ['body'];

    protected function casts(): array
    {
        return [
            'kind' => CaseNoteKind::class,
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('case notes are append-only'));
        static::deleting(fn () => throw new \LogicException('case notes are append-only'));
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
