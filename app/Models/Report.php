<?php

namespace App\Models;

use App\Enums\ReportType;
use App\Models\Concerns\ScopedToClient;
use App\Support\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A generated PDF report (FR-16). The file sits on the private disk under a random name; this row
 * records what it covers, who made it and its SHA-256. Append-only, like case evidence (FR-10).
 */
class Report extends Model
{
    use ScopedToClient;

    const UPDATED_AT = null;

    // Every column is decided by ReportService, so nothing is fillable.
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'type' => ReportType::class,
            'period_start' => 'date',
            'period_end' => 'date',
            'size' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('reports are append-only'));
        static::deleting(fn () => throw new \LogicException('reports are append-only'));
    }

    /**
     * The reports a user may list and download (wireframe 16): every type with reports.export, only
     * monthly client reports with portal.monthly_report, nothing otherwise. Always inside the shared
     * client scope (FR-14).
     */
    public function scopeDownloadableBy(Builder $query, User $user): Builder
    {
        $query->visibleTo($user);

        return match (true) {
            $user->can('reports.export') => $query,
            $user->can('portal.monthly_report') => $query->where('type', ReportType::MonthlyClient->value),
            default => $query->whereRaw('0 = 1'),
        };
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function incidentCase(): BelongsTo
    {
        return $this->belongsTo(IncidentCase::class, 'case_id');
    }

    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function periodLabel(): string
    {
        return $this->period_start === null ? '—' : ReportPeriod::containing($this->type, $this->period_start)->label();
    }

    public function scopeLabel(): string
    {
        return match ($this->type) {
            ReportType::Incident => 'CASE-'.$this->case_id,
            ReportType::MonthlyClient => (string) $this->client?->name,
            default => 'All clients',
        };
    }

    /** The download name, e.g. "monthly-client-report-cla-2026-10.pdf". Plain ASCII, no internal text. */
    public function fileName(): string
    {
        return Str::slug(match ($this->type) {
            ReportType::Incident => 'incident report case '.$this->case_id,
            ReportType::MonthlyClient => 'monthly client report '.$this->client?->code.' '.$this->period_start->format('Y-m'),
            default => $this->type->label().' '.$this->period_start->format('Y-m-d'),
        }).'.pdf';
    }
}
