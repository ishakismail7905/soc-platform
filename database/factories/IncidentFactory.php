<?php

namespace Database\Factories;

use App\Enums\AlertSeverity;
use App\Enums\IncidentStatus;
use App\Enums\RuleCode;
use App\Models\Client;
use App\Models\Incident;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Fictional incidents. Attacker IPs only from the RFC 5737 documentation ranges.
 *
 * @extends Factory<Incident>
 */
class IncidentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'rule' => RuleCode::R1,
            'title' => 'Several alerts from 203.0.113.'.fake()->numberBetween(1, 254),
            'severity' => AlertSeverity::Medium,
            'status' => IncidentStatus::Open,
            'first_seen_at' => now()->subMinutes(10),
            'last_seen_at' => now()->subMinutes(5),
        ];
    }

    public function forClient(Client $client): static
    {
        return $this->state(['client_id' => $client->id]);
    }
}
