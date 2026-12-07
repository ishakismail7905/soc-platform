<?php

namespace Database\Factories;

use App\Enums\AlertChannel;
use App\Enums\AlertEventType;
use App\Enums\AlertSeverity;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Fictional alerts. IPs only from the RFC 5737 documentation ranges.
 *
 * @extends Factory<Alert>
 */
class AlertFactory extends Factory
{
    public function definition(): array
    {
        $raw = json_encode(['title' => 'Failed login', 'n' => fake()->unique()->randomNumber(8)]);

        return [
            'client_id' => Client::factory(),
            'alert_source_id' => null,
            'channel' => AlertChannel::Upload,
            'source_tool' => 'Server-Auth',
            'external_id' => null,
            'severity' => AlertSeverity::Medium,
            'severity_reported' => 'medium',
            'status' => 'new',
            'title' => 'Failed login',
            'event_type' => AlertEventType::AuthFailure,
            'asset' => 'app-srv-01',
            'source_ip' => '203.0.113.'.fake()->numberBetween(1, 254),
            'destination_ip' => '192.0.2.'.fake()->numberBetween(1, 254),
            'detected_at' => now()->subMinutes(5),
            'received_at' => now(),
            'raw_payload' => $raw,
            'raw_hash' => hash('sha256', $raw),
        ];
    }

    public function forClient(Client $client): static
    {
        return $this->state(['client_id' => $client->id]);
    }

    public function fromSource(AlertSource $source): static
    {
        return $this->state([
            'client_id' => $source->client_id,
            'alert_source_id' => $source->id,
            'key_prefix' => $source->key_prefix,
            'channel' => AlertChannel::Api,
            'source_tool' => $source->name,
        ]);
    }

    /** A platform alert with no client (e.g. a staff lockout). */
    public function internal(): static
    {
        return $this->state(['client_id' => null, 'channel' => AlertChannel::System, 'source_tool' => 'SOC Platform']);
    }
}
