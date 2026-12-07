<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertChannel;
use App\Enums\AlertEventType;
use App\Enums\RuleCode;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Models\CorrelationRule;
use App\Models\Incident;
use App\Support\CaseTimeline;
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

    /**
     * Sprint 3: one scenario per rule. On an otherwise quiet client each one builds exactly
     * one incident, with its case, by the expected rule, and every alert it sent is in it.
     */
    private function assertOneIncident(RuleCode $rule, int $alerts): Incident
    {
        $incident = Incident::sole();
        $this->assertSame($rule, $incident->rule);
        $this->assertSame($this->source->client_id, $incident->client_id);
        $this->assertNotNull($incident->incidentCase);
        $this->assertSame($alerts, Alert::count());
        $this->assertSame($alerts, $incident->alerts()->count(), 'every simulated alert joined the incident');
        foreach (Alert::all() as $alert) {
            foreach ([$alert->source_ip, $alert->destination_ip] as $ip) {
                $this->assertTrue($ip === null || DocumentationIp::contains($ip), "{$ip} is not an RFC 5737 address");
            }
        }

        return $incident;
    }

    public function test_same_ip_scenario_builds_one_r1_incident(): void
    {
        $this->artisan('soc:simulate-alerts', ['scenario' => 'same-ip', '--source' => $this->source->id])->assertSuccessful();

        $this->assertOneIncident(RuleCode::R1, 2);
        $this->assertCount(1, Alert::pluck('source_ip')->unique());
    }

    public function test_rule_scenarios_follow_the_rule_settings(): void
    {
        CorrelationRule::where('code', 'R1')->update(['threshold' => 4, 'window_minutes' => 5]);

        $this->artisan('soc:simulate-alerts', ['scenario' => 'same-ip', '--source' => $this->source->id])->assertSuccessful();

        $this->assertOneIncident(RuleCode::R1, 4);
        $times = Alert::pluck('detected_at');
        $this->assertLessThan(5 * 60, $times->min()->diffInSeconds($times->max()), 'all inside the 5-minute window');
    }

    public function test_multi_tool_scenario_builds_one_r3_incident_from_two_sources(): void
    {
        // For API sources the tool is the source's name, so a second tool means a second source of the same client.
        $edr = AlertSource::factory()->create(['client_id' => $this->source->client_id, 'name' => 'EDR-01']);

        $this->artisan('soc:simulate-alerts', ['scenario' => 'multi-tool', '--source' => $this->source->id, '--also' => [$edr->id]])
            ->assertSuccessful();

        $this->assertOneIncident(RuleCode::R3, 2);
        $this->assertEqualsCanonicalizing(['VPN-GW', 'EDR-01'], Alert::pluck('source_tool')->all());
        $this->assertCount(1, Alert::pluck('asset')->unique());
    }

    public function test_multi_tool_refuses_a_missing_or_foreign_second_source(): void
    {
        $foreign = AlertSource::factory()->create(['name' => 'EDR-X']); // another client

        $this->artisan('soc:simulate-alerts', ['scenario' => 'multi-tool', '--source' => $this->source->id])->assertFailed();
        $this->artisan('soc:simulate-alerts', ['scenario' => 'multi-tool', '--source' => $this->source->id, '--also' => [$foreign->id]])
            ->assertFailed();
        $this->artisan('soc:simulate-alerts', ['scenario' => 'multi-tool', '--source' => $this->source->id, '--also' => [$this->source->id]])
            ->assertFailed();

        $this->assertSame(0, Alert::count());
    }

    public function test_spread_scenario_builds_one_r4_incident(): void
    {
        $this->artisan('soc:simulate-alerts', ['scenario' => 'spread', '--source' => $this->source->id])->assertSuccessful();

        $this->assertOneIncident(RuleCode::R4, 3);
        $this->assertCount(1, Alert::pluck('event_type')->unique());
        $this->assertCount(3, Alert::pluck('asset')->unique());
    }

    public function test_malware_server_scenario_opens_a_case_at_once(): void
    {
        $this->artisan('soc:simulate-alerts', ['scenario' => 'malware-server', '--source' => $this->source->id])->assertSuccessful();

        $incident = $this->assertOneIncident(RuleCode::Auto, 1);
        $alert = Alert::sole();
        $this->assertSame(AlertEventType::Malware, $alert->event_type);
        $this->assertSame('server', $alert->asset_type->value);
        $this->assertSame($incident->id, $alert->incident_id);
    }

    public function test_rule_scenario_refuses_a_rule_that_is_off_or_too_few_alerts(): void
    {
        CorrelationRule::where('code', 'R4')->update(['enabled' => false]);
        $this->artisan('soc:simulate-alerts', ['scenario' => 'spread', '--source' => $this->source->id])->assertFailed();

        $this->artisan('soc:simulate-alerts', ['scenario' => 'same-ip', '--source' => $this->source->id, '--count' => 1])->assertFailed();
        $this->artisan('soc:simulate-alerts', ['scenario' => 'malware-server', '--source' => $this->source->id, '--count' => 2])->assertFailed();

        $this->assertSame(0, Alert::count());
    }

    public function test_brute_force_scenario_becomes_one_high_r2_incident(): void
    {
        $this->artisan('soc:simulate-alerts', ['scenario' => 'brute-force', '--source' => $this->source->id, '--count' => 8])->assertSuccessful();

        $incident = Incident::sole();
        $this->assertSame(['R2', 'high', 9], [$incident->rule->value, $incident->severity->value, $incident->alerts()->count()]);

        // The case timeline says who raised the severity, with no empty brackets.
        $text = CaseTimeline::for($incident->incidentCase)->pluck('text')->implode(' | ');
        $this->assertStringNotContainsString('()', $text);
    }
}
