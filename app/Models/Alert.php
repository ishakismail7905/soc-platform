<?php

namespace App\Models;

use App\Enums\AlertChannel;
use App\Enums\AlertEventType;
use App\Enums\AlertSeverity;
use App\Enums\AssetType;
use App\Models\Concerns\ScopedToClient;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One alert (FR-2). Created only by App\Services\AlertIngestor.
 * What was received (client, source, raw payload, reported values) is locked by a database trigger.
 */
class Alert extends Model
{
    use HasFactory, ScopedToClient;

    // Descriptive fields only. client_id, alert_source_id, channel, source_tool, raw_payload,
    // raw_hash and the reported values are set by the ingestion service with forceFill.
    protected $fillable = [
        'external_id', 'severity', 'title', 'description', 'event_type', 'category',
        'asset', 'asset_type', 'source_ip', 'destination_ip', 'destination_port', 'username', 'detected_at',
    ];

    protected function casts(): array
    {
        return [
            'severity' => AlertSeverity::class,
            'channel' => AlertChannel::class,
            'event_type' => AlertEventType::class,
            'asset_type' => AssetType::class,
            'destination_port' => 'integer',
            'detected_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(AlertSource::class, 'alert_source_id');
    }

    /** The ID shown on wireframes 05 and 06. */
    public function reference(): string
    {
        return 'ALR-'.$this->id;
    }
}
