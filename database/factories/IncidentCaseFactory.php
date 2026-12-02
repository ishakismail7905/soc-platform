<?php

namespace Database\Factories;

use App\Enums\CaseStatus;
use App\Models\Incident;
use App\Models\IncidentCase;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IncidentCase>
 */
class IncidentCaseFactory extends Factory
{
    public function definition(): array
    {
        return [
            'incident_id' => Incident::factory(),
            'client_id' => fn (array $attributes) => Incident::find($attributes['incident_id'])->client_id,
            'title' => fn (array $attributes) => Incident::find($attributes['incident_id'])->title,
            'severity' => fn (array $attributes) => Incident::find($attributes['incident_id'])->severity,
            'status' => CaseStatus::Open,
            'opened_at' => now(),
            'timers_started_at' => fn (array $attributes) => $attributes['opened_at'],
        ];
    }

    /** The case of an existing incident, with its client and severity. */
    public function forIncident(Incident $incident): static
    {
        return $this->state([
            'incident_id' => $incident->id,
            'client_id' => $incident->client_id,
            'title' => $incident->title,
            'severity' => $incident->severity,
        ]);
    }
}
