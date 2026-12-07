<?php

namespace App\Support;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\TargetFlag;
use App\Models\IncidentCase;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The in-system escalation banner (Section 3.5.3.2, wireframe 03, D-2): cases the target monitor
 * flagged near or past target, shown to the people who assign cases (IT Manager and Super Admin,
 * both hold cases.assign). A target only counts while it is still running: the acknowledgement
 * while the case is Open, the resolution while it is Open or In Progress. At most five are named,
 * breached first, Critical first; the rest are counted. Two small queries on the status/flag index.
 */
final class EscalationBanner
{
    public const LIMIT = 5;

    /**
     * @param  list<array{id: int, reference: string, severity: string, text: string, ceo: bool}>  $items
     */
    private function __construct(
        public readonly array $items,
        public readonly int $more,
        public readonly int $breached,
        public readonly int $near,
        public readonly int $critical,
    ) {}

    public static function for(?User $user): ?self
    {
        if ($user === null || ! $user->can('cases.assign')) {
            return null;
        }

        $breachedSql = self::BREACHED_SQL;

        $totals = self::query($user)
            ->selectRaw('count(*) as total')
            ->selectRaw("sum(cases.severity = 'critical') as critical")
            ->selectRaw("sum({$breachedSql}) as breached")
            ->toBase()->first();

        if ((int) $totals->total === 0) {
            return null;
        }

        $near = (int) config('soc.targets.near_percent');
        $items = self::query($user)
            ->orderByRaw("case when {$breachedSql} then 0 else 1 end")
            ->orderByRaw("field(cases.severity, 'critical', 'high', 'medium', 'low')")
            ->orderBy('cases.id')
            ->limit(self::LIMIT)
            ->get(['id', 'severity', 'status', 'ack_flag', 'resolve_flag'])
            ->map(function (IncidentCase $case) use ($near) {
                $ackRunning = $case->status === CaseStatus::Open;
                $text = match (true) {
                    $ackRunning && $case->ack_flag === TargetFlag::Breached => 'acknowledgement target breached',
                    $case->resolve_flag === TargetFlag::Breached => 'resolution target breached',
                    $ackRunning && $case->ack_flag === TargetFlag::Near => "{$near}% of acknowledgement target used",
                    default => "{$near}% of resolution target used",
                };

                return [
                    'id' => $case->id,
                    'reference' => $case->reference(),
                    'severity' => ucfirst($case->severity->value),
                    'text' => $text,
                    'ceo' => $case->severity === AlertSeverity::Critical,
                ];
            })->all();

        return new self($items, (int) $totals->total - count($items), (int) $totals->breached, (int) $totals->total - (int) $totals->breached, (int) $totals->critical);
    }

    /** SQL: the case's running target is past due (true/false), for sorting and counting. */
    public const BREACHED_SQL = "((cases.status = 'open' and cases.ack_flag = 'breached') or cases.resolve_flag = 'breached')";

    private static function query(User $user): Builder
    {
        return self::needingAttention(IncidentCase::visibleTo($user));
    }

    /**
     * Narrows an already scoped case query to cases whose running target is near or breached.
     * Shared with the dashboard's "Cases near or past response target" list (Plan 5).
     */
    public static function needingAttention(Builder $cases): Builder
    {
        $flags = [TargetFlag::Near->value, TargetFlag::Breached->value];

        return $cases
            ->whereIn('cases.status', [CaseStatus::Open->value, CaseStatus::InProgress->value])
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('cases.status', CaseStatus::Open->value)->whereIn('cases.ack_flag', $flags))
                ->orWhereIn('cases.resolve_flag', $flags));
    }
}
