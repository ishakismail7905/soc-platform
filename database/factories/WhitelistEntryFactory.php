<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WhitelistEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Fictional whitelist entries, RFC 5737 ranges only. client_id null = all clients.
 *
 * @extends Factory<WhitelistEntry>
 */
class WhitelistEntryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'cidr' => '198.51.100.'.fake()->numberBetween(1, 254).'/32',
            'label' => 'Vulnerability scanner',
            'client_id' => null,
            'expires_at' => null,
            'created_by' => User::factory(),
        ];
    }
}
