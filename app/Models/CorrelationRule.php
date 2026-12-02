<?php

namespace App\Models;

use App\Enums\AlertSeverity;
use App\Enums\RuleCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One correlation rule (FR-3) with its editable threshold and window (FR-4).
 * The four rows are created by the migration; rules are switched off, never deleted.
 */
class CorrelationRule extends Model
{
    // code is fixed by the migration; updated_by is set by the service that logs RULE_UPDATE.
    protected $fillable = ['enabled', 'threshold', 'window_minutes', 'escalate_to'];

    protected function casts(): array
    {
        return [
            'code' => RuleCode::class,
            'enabled' => 'boolean',
            'threshold' => 'integer',
            'window_minutes' => 'integer',
            'escalate_to' => AlertSeverity::class,
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** The condition in words, as in wireframe 08. */
    public function condition(): string
    {
        return match ($this->code) {
            RuleCode::R1 => 'Alerts from the same source IP',
            RuleCode::R2 => 'Failed logins on one account or host; raise to '.($this->escalate_to?->label() ?? 'HIGH')
                .' if followed by a successful login from the same IP',
            RuleCode::R3 => 'Alerts from different tools on the same host',
            RuleCode::R4 => 'Same event type on several hosts of one client',
            default => '',
        };
    }

    /** What the threshold counts: "2+ alerts", "5 failures", "2+ tools", "3+ hosts". */
    public function thresholdLabel(): string
    {
        return match ($this->code) {
            RuleCode::R2 => "{$this->threshold} failures",
            RuleCode::R3 => "{$this->threshold}+ tools",
            RuleCode::R4 => "{$this->threshold}+ hosts",
            default => "{$this->threshold}+ alerts",
        };
    }

    /** The label of the threshold field in the edit form. */
    public function thresholdField(): string
    {
        return match ($this->code) {
            RuleCode::R2 => 'Failed-login threshold',
            RuleCode::R3 => 'Different tools needed',
            RuleCode::R4 => 'Hosts needed',
            default => 'Alerts needed',
        };
    }

    /** "15 min", "1 h", "1 h 30 min". */
    public function windowLabel(): string
    {
        $h = intdiv($this->window_minutes, 60);
        $m = $this->window_minutes % 60;

        return trim(($h ? "{$h} h " : '').($m || ! $h ? "{$m} min" : ''));
    }
}
