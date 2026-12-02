<?php

namespace App\Support;

use App\Enums\RuleCode;

/**
 * What the correlation engine did with one alert, for the processing trace (wireframe 06).
 * status: suppressed (whitelisted at ingestion), linked (in an incident), new (no rule matched)
 * or skipped (already handled earlier, e.g. grouped while another alert was processed).
 */
final class CorrelationOutcome
{
    public function __construct(
        public string $status,
        public ?RuleCode $rule = null,
        public ?int $incidentId = null,
        public bool $created = false,
        public bool $escalated = false,
    ) {}
}
