<?php

namespace App\Enums;

/** The four PDF reports of FR-16 (wireframe 16). */
enum ReportType: string
{
    case Incident = 'incident';
    case Daily = 'daily';
    case Weekly = 'weekly';
    case MonthlyClient = 'monthly_client';

    public function label(): string
    {
        return match ($this) {
            self::Incident => 'Incident report',
            self::Daily => 'Daily summary',
            self::Weekly => 'Weekly summary',
            self::MonthlyClient => 'Monthly client report',
        };
    }

    /** The wording of the "Report type" list and table. */
    public function option(): string
    {
        return match ($this) {
            self::Incident => 'Incident report (full timeline)',
            self::MonthlyClient => 'Monthly client report (PDF)',
            default => $this->label(),
        };
    }

    public function scope(): string
    {
        return match ($this) {
            self::Incident => 'One case',
            self::MonthlyClient => 'One client',
            default => 'Internal, all clients',
        };
    }

    public function whoCanExport(): string
    {
        return 'IT Manager, Super Admin'.($this === self::MonthlyClient ? ', that Client Viewer' : '');
    }

    /** Everything except the monthly client report is for Ardia Nexus staff only. */
    public function isInternal(): bool
    {
        return $this !== self::MonthlyClient;
    }
}
