<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertChannel;
use App\Enums\AlertEventType;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Support\DocumentationIp;
use Tests\TestCase;

/**
 * The simulator replays realistic traffic through the real ingestion path, using only
 * RFC 5737 documentation addresses (fictional data rule). FR-3 brute force: 5 fails in 5 minutes.
 */
class SimulateAlertsTest extends TestCase
{
    private AlertSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = AlertSource::factory()->create(['client_id' => Client::factory()->create()->id, 'name' => 'VPN-GW']);
    }

    public function test_brute_force_scenario_tells_the_story(): void
    {
        $this->artisan('soc:simulate-alerts', ['scenario' => 'brute-force', '--source' => $this->source->id, '--count' => 10])
            ->assertSuccessful();

        $alerts = Alert::orderBy('detected_at')->orderBy('id')->get();
        $this->assertCount(11, $alerts);
        $this->assertCount(1, $alerts->pluck('source_ip')->unique(), 'One attacker IP');
        $this->assertTrue($alerts->every(fn (Alert $a) => $a->channel === AlertChannel::Simulator && $a->client_id === $this->source->client_id));

        $failures = $alerts->filter(fn (Alert $a) => $a->event_type === AlertEventType::AuthFailure);
        $this->assertCount(10, $failures);
        $this->assertSame(AlertEventType::AuthSuccess, $alerts->last()->event_type, 'The story ends with a successful login');

        // At least 5 failures inside some 5-minute window (FR-3 brute-force rule).
        $times = $failures->pluck('detected_at')->values();
        $densest = 0;
        foreach ($times as $i => $start) {
            $densest = max($densest, $times->filter(fn ($t) => $t->between($start, $start->copy()->addMinutes(5)))->count());
        }
        $this->assertGreaterThanOrEqual(5, $densest);
    }

    public function test_every_generated_ip_is_a_documentation_address(): void
    {
        $this->artisan('soc:simulate-alerts', ['scenario' => 'noise', '--source' => $this->source->id, '--count' => 500])
            ->assertSuccessful();

        $this->assertSame(500, Alert::count());
        foreach (Alert::all() as $alert) {
            foreach ([$alert->source_ip, $alert->destination_ip] as $ip) {
                $this->assertTrue($ip === null || DocumentationIp::contains($ip), "{$ip} is not an RFC 5737 address");
            }
        }
        $this->assertGreaterThan(3, Alert::distinct()->count('event_type'), 'Noise should mix event types');
    }

    public function test_documentation_ip_helper(): void
    {
        foreach (['192.0.2.1', '198.51.100.254', '203.0.113.0'] as $ip) {
            $this->assertTrue(DocumentationIp::contains($ip), $ip);
        }
        foreach (['10.1.0.5', '192.0.3.1', '8.8.8.8', 'not-an-ip'] as $ip) {
            $this->assertFalse(DocumentationIp::contains($ip), $ip);
        }
        $this->assertTrue(DocumentationIp::contains(DocumentationIp::random()));
    }

    public function test_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('soc:simulate-alerts', ['scenario' => 'noise', '--source' => $this->source->id])->assertFailed();
        $this->assertSame(0, Alert::count());
    }

    public function test_refuses_revoked_internal_or_missing_sources_and_bad_options(): void
    {
        $revoked = AlertSource::factory()->revoked()->create();
        $internal = AlertSource::where('is_internal', true)->firstOrFail();

        foreach ([$revoked->id, $internal->id, 999999] as $id) {
            $this->artisan('soc:simulate-alerts', ['scenario' => 'noise', '--source' => $id])->assertFailed();
        }
        $this->artisan('soc:simulate-alerts', ['scenario' => 'noise', '--source' => $this->source->id, '--count' => 0])->assertFailed();
        $this->artisan('soc:simulate-alerts', ['scenario' => 'noise', '--source' => $this->source->id, '--count' => 10001])->assertFailed();
        $this->artisan('soc:simulate-alerts', ['scenario' => 'ransomware', '--source' => $this->source->id])->assertFailed();

        $this->assertSame(0, Alert::count());
    }
}
