<?php

namespace App\Models;

use App\Enums\AlertSeverity;
use App\Enums\TargetUnit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Acknowledgement and resolution targets for one severity (FR-9). client_id null is the default;
 * a row with a client overrides it for that client (wireframe 13).
 */
class ResponseTarget extends Model
{
    // client_id, severity and updated_by are set by the targets service.
    protected $fillable = ['ack_value', 'ack_unit', 'resolve_value', 'resolve_unit', 'reason'];

    protected function casts(): array
    {
        return [
            'severity' => AlertSeverity::class,
            'ack_value' => 'integer',
            'ack_unit' => TargetUnit::class,
            'resolve_value' => 'integer',
            'resolve_unit' => TargetUnit::class,
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
