<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Client Viewer's comment on one of their own cases (D-3, wireframe 17). Append-only: the
 * database triggers refuse UPDATE and DELETE, and the model refuses them first (FR-10).
 */
class CaseComment extends Model
{
    const UPDATED_AT = null;

    // case_id and user_id are set by the case service.
    protected $fillable = ['body'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('case comments are append-only'));
        static::deleting(fn () => throw new \LogicException('case comments are append-only'));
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
