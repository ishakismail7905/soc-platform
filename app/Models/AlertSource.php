<?php

namespace App\Models;

use App\Enums\SourceType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A registered alert source with its own API key (FR-1: one key for one source).
 * Created, rotated and revoked only through App\Services\AlertSourceService.
 */
class AlertSource extends Model
{
    use HasFactory;

    // client_id, is_internal, key_prefix, key_hash, key_rotated_at and revoked_at are set by the service.
    protected $fillable = ['name', 'type'];

    protected $hidden = ['key_hash'];

    protected function casts(): array
    {
        return [
            'type' => SourceType::class,
            'is_internal' => 'boolean',
            'key_rotated_at' => 'datetime',
            'revoked_at' => 'datetime',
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

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /** What the screens show instead of the key: the prefix only. */
    public function maskedKey(): string
    {
        return 'anx_'.$this->key_prefix.'_••••';
    }
}
