<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A safe IP or range whose alerts are suppressed (FR-4). client_id null = all clients.
 * Removal sets removed_at and removed_by; entries are never deleted.
 */
class WhitelistEntry extends Model
{
    use HasFactory;

    // client_id, created_by and the removal fields are set by the whitelist service.
    protected $fillable = ['cidr', 'label', 'expires_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function removedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }
}
