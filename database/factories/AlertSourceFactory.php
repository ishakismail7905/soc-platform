<?php

namespace Database\Factories;

use App\Enums\SourceType;
use App\Models\AlertSource;
use App\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AlertSource>
 */
class AlertSourceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'name' => fake()->unique()->bothify('SRC-##??'),
            'type' => SourceType::ServerAuth,
            'is_internal' => false,
            'key_prefix' => Str::lower(Str::random(8)),
            'key_hash' => hash('sha256', Str::random(40)),
        ];
    }

    public function revoked(): static
    {
        return $this->state(['revoked_at' => now()]);
    }
}
