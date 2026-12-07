<?php

namespace App\Support;

use App\Enums\ReportType;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Models\User;

/** Which report is wanted: the type with its case, client or period. Same object for preview, PDF and schedule. */
final readonly class ReportSpec
{
    private function __construct(
        public ReportType $type,
        public ?ReportPeriod $period = null,
        public ?Client $client = null,
        public ?IncidentCase $case = null,
    ) {}

    public static function incident(IncidentCase $case): self
    {
        return new self(ReportType::Incident, case: $case);
    }

    /** Daily or weekly summary, always over all clients. */
    public static function summary(ReportType $type, ReportPeriod $period): self
    {
        if (! in_array($type, [ReportType::Daily, ReportType::Weekly], true) || $period->type !== $type) {
            throw new \InvalidArgumentException('A summary is daily or weekly, with a period of the same length.');
        }

        return new self($type, $period);
    }

    public static function monthlyClient(Client $client, ReportPeriod $period): self
    {
        if ($period->type !== ReportType::MonthlyClient) {
            throw new \InvalidArgumentException('A monthly report needs a month.');
        }

        return new self(ReportType::MonthlyClient, $period, $client);
    }

    public function clientId(): ?int
    {
        return $this->client?->id ?? $this->case?->client_id;
    }

    /**
     * Who may preview or generate it (Table 3.2, wireframe 16): reports.export, and only what the
     * shared client rule (FR-14) lets that person see. A summary of all clients needs all clients.
     */
    public function allowedFor(User $user): bool
    {
        return $user->can('reports.export') && match ($this->type) {
            ReportType::Incident => IncidentCase::visibleTo($user)->whereKey($this->case->id)->exists(),
            ReportType::MonthlyClient => $user->canAccessClient($this->client),
            ReportType::Daily, ReportType::Weekly => $user->accessibleClientIds() === null,
        };
    }

    /** For the activity log. @return array<string, mixed> */
    public function logProperties(): array
    {
        return array_filter([
            'client_id' => $this->clientId(),
            'type' => $this->type->value,
            'case' => $this->case?->reference(),
            'period' => $this->period?->label(),
        ], fn ($value) => $value !== null);
    }
}
