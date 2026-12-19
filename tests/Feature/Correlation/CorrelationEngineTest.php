<?php

namespace Tests\Feature\Correlation;

use App\Enums\AlertChannel;
use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\IncidentStatus;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Models\CorrelationRule;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\AlertIngestor;
use App\Services\CorrelationEngine;
use App\Services\WhitelistService;
use App\Support\AlertPayload;
use App\Support\AuditEvent;
use App\Support\ProcessingTrace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

/**
 * The correlation engine (FR-3, FR-4, FR-5, Section 3.5.3.1, Figure 3.26):
 * whitelist, auto-case, rules R1 to R4 by precedence (D-1), one incident and case per pattern (D-2),
 * per-client grouping and locking, windows on detected time.
 */
class CorrelationEngineTest extends TestCase
{
    private Client $client;

    private Carbon $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['code' => 'CLA']);
        $this->t0 = Carbon::parse('2026-12-01 10:00:00');
    }

    /**
     * A stored alert with nothing in common with any other unless the test says so:
     * no IPs, its own asset, a quiet event type.
     */
    private function alert(array $attributes = [], ?Client $client = null): Alert
    {
        static $n = 0;
        $n++;

        return Alert::factory()->create(array_merge([
            'client_id' => ($client ?? $this->client)->id,
            'event_type' => 'other',
            'asset' => 'host-'.$n,
            'source_tool' => 'Tool-A',
            'severity' => 'low',
            'source_ip' => null,
            'destination_ip' => null,
            'detected_at' => $this->t0,
            'received_at' => $this->t0,
        ], $attributes));
    }

    /** Store an alert and correlate it, as ingestion does. */
    private function arrive(array $attributes = [], ?Client $client = null): Alert
    {
        $alert = $this->alert($attributes, $client);
        app(CorrelationEngine::class)->process($alert);

        return $alert->fresh();
    }

    private function at(int $minutes, int $seconds = 0): Carbon
    {
        return $this->t0->copy()->addMinutes($minutes)->addSeconds($seconds);
    }

    private function setRule(string $code, array $values): void
    {
        CorrelationRule::where('code', $code)->firstOrFail()->forceFill($values)->save();
    }

    public function test_r1_groups_same_ip_within_15_minutes_and_not_outside(): void
    {
        $a1 = $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'port_scan']);
        $this->assertSame('new', $a1->status);
        $a2 = $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'port_scan', 'detected_at' => $this->at(14, 59)]);

        $this->assertSame('linked', $a2->status);
        $this->assertSame(RuleCode::R1, $a2->correlation_rule);
        $this->assertSame($a2->incident_id, $a1->fresh()->incident_id);
        $this->assertSame(RuleCode::R1, $a2->incident->rule);

        $b1 = $this->arrive(['source_ip' => '198.51.100.20', 'event_type' => 'web_attack']);
        $b2 = $this->arrive(['source_ip' => '198.51.100.20', 'event_type' => 'firewall_block', 'detected_at' => $this->at(15, 1)]);
        $this->assertSame('new', $b1->fresh()->status);
        $this->assertSame('new', $b2->status);
        $this->assertSame(1, Incident::count());
    }

    public function test_r2_five_failures_in_five_minutes_then_success_raises_to_high(): void
    {
        $failure = ['event_type' => 'auth_failure', 'username' => 'staff01', 'asset' => 'vpn-gw', 'source_ip' => '203.0.113.66'];
        foreach (range(0, 4) as $i) {
            $this->arrive($failure + ['detected_at' => $this->at($i)]);
        }

        $incident = Incident::sole();
        $this->assertSame(RuleCode::R2, $incident->rule);
        $this->assertSame(AlertSeverity::Low, $incident->severity);

        $success = $this->arrive(['event_type' => 'auth_success', 'username' => 'staff01', 'asset' => 'vpn-gw',
            'source_ip' => '203.0.113.66', 'detected_at' => $this->at(5)]);

        $this->assertSame($incident->id, $success->incident_id);
        $this->assertSame(RuleCode::R2, $success->correlation_rule);
        $this->assertSame(AlertSeverity::High, $incident->fresh()->severity);
        $this->assertSame(AlertSeverity::High, $incident->incidentCase->fresh()->severity);
        $this->assertSame(1, Incident::count());
        $this->assertSame(6, $incident->alerts()->count());

        // Four failures for another account are not brute force under the default threshold of five.
        foreach (range(0, 3) as $i) {
            $this->arrive(['event_type' => 'auth_failure', 'username' => 'staff02', 'asset' => 'mail-gw', 'detected_at' => $this->at($i)]);
        }
        $this->assertSame(1, Incident::count());
    }

    public function test_r2_takes_precedence_over_r1_for_a_brute_force_from_one_ip(): void
    {
        // One at a time: R1 groups the first two, then R2 takes over the same incident at the fifth.
        $failure = ['event_type' => 'auth_failure', 'username' => 'staff01', 'asset' => 'vpn-gw', 'source_ip' => '203.0.113.66'];
        $this->arrive($failure + ['detected_at' => $this->at(0)]);
        $second = $this->arrive($failure + ['detected_at' => $this->at(1)]);
        $this->assertSame(RuleCode::R1, $second->incident->rule);
        foreach (range(2, 4) as $i) {
            $last = $this->arrive($failure + ['detected_at' => $this->at($i)]);
        }

        $this->assertSame(1, Incident::count());
        $this->assertSame(RuleCode::R2, $last->correlation_rule);
        $this->assertSame(RuleCode::R2, Incident::sole()->rule);

        // In one batch, R2 wins straight away.
        $source = AlertSource::factory()->create(['client_id' => Client::factory()->create()->id]);
        $items = [];
        foreach (range(0, 4) as $i) {
            $item = ['external_id' => 'bf-'.$i, 'severity' => 'low', 'title' => 'Failed VPN login', 'event_type' => 'auth_failure',
                'asset' => 'vpn-gw', 'username' => 'staff01', 'source_ip' => '198.51.100.77',
                'detected_at' => $this->at($i)->toIso8601String()];
            [$data] = AlertPayload::check($item);
            $items[] = ['data' => $data, 'raw' => json_encode($item)];
        }
        app(AlertIngestor::class)->ingest($source, null, array_reverse($items), AlertChannel::Api);

        $incident = Incident::where('client_id', $source->client_id)->sole();
        $this->assertSame(RuleCode::R2, $incident->rule);
        $this->assertSame(['R2'], $incident->alerts()->pluck('correlation_rule')->map->value->unique()->values()->all());
        $this->assertSame(5, $incident->alerts()->count());
    }

    public function test_r3_two_tools_on_one_asset(): void
    {
        // The same tool twice on one asset is not R3.
        $this->arrive(['asset' => 'db-srv-02', 'source_tool' => 'EDR-01', 'event_type' => 'port_scan']);
        $this->arrive(['asset' => 'db-srv-02', 'source_tool' => 'EDR-01', 'event_type' => 'web_attack', 'detected_at' => $this->at(5)]);
        $this->assertSame(0, Incident::count());

        $this->arrive(['asset' => 'db-srv-01', 'source_tool' => 'EDR-01', 'event_type' => 'availability']);
        $second = $this->arrive(['asset' => 'db-srv-01', 'source_tool' => 'IDS-01', 'event_type' => 'policy_violation', 'detected_at' => $this->at(29)]);

        $this->assertSame(RuleCode::R3, $second->correlation_rule);
        $this->assertSame(2, $second->incident->alerts()->count());
    }

    public function test_r4_same_event_on_three_hosts_within_an_hour(): void
    {
        $a = $this->arrive(['event_type' => 'web_attack', 'asset' => 'web-01']);
        $b = $this->arrive(['event_type' => 'web_attack', 'asset' => 'web-02', 'detected_at' => $this->at(20)]);
        $this->assertSame('new', $b->status);
        $c = $this->arrive(['event_type' => 'web_attack', 'asset' => 'web-03', 'detected_at' => $this->at(60)]);

        $this->assertSame(RuleCode::R4, $c->correlation_rule);
        $this->assertSame(3, $c->incident->alerts()->count());
        $this->assertSame($c->incident_id, $a->fresh()->incident_id);

        // A fourth host more than an hour after the first two but within the hour of the third still joins.
        $d = $this->arrive(['event_type' => 'web_attack', 'asset' => 'web-04', 'detected_at' => $this->at(100)]);
        $this->assertSame($c->incident_id, $d->incident_id);
        $this->assertSame(1, Incident::count());
    }

    public function test_critical_and_malware_on_server_open_a_case_at_once_but_malware_on_a_workstation_does_not(): void
    {
        $critical = $this->arrive(['severity' => 'critical', 'event_type' => 'web_attack']);
        $this->assertSame('linked', $critical->status);
        $this->assertSame(RuleCode::Auto, $critical->correlation_rule);
        $this->assertSame(RuleCode::Auto, $critical->incident->rule);
        $this->assertSame(AlertSeverity::Critical, $critical->incident->severity);
        $this->assertSame(CaseStatus::Open, $critical->incident->incidentCase->status);

        $serverMalware = $this->arrive(['severity' => 'high', 'event_type' => 'malware', 'asset_type' => 'server', 'detected_at' => $this->at(1)]);
        $this->assertSame(RuleCode::Auto, $serverMalware->incident->rule);
        $this->assertNotSame($critical->incident_id, $serverMalware->incident_id);

        $laptopMalware = $this->arrive(['severity' => 'high', 'event_type' => 'malware', 'asset_type' => 'workstation', 'detected_at' => $this->at(2)]);
        $this->assertSame('new', $laptopMalware->status);
        $this->assertNull($laptopMalware->incident_id);

        $this->assertSame(2, IncidentCase::count());
    }

    public function test_repeated_server_malware_on_one_asset_joins_the_open_auto_case_but_not_a_resolved_one(): void
    {
        $malware = ['severity' => 'high', 'event_type' => 'malware', 'asset_type' => 'server', 'asset' => 'app-srv-01'];
        $first = $this->arrive($malware);
        $second = $this->arrive($malware + ['detected_at' => $this->at(1)]);

        $this->assertSame($first->incident_id, $second->incident_id);
        $this->assertSame(RuleCode::Auto, $second->correlation_rule);
        $this->assertSame(1, IncidentCase::count());
        $steps = collect(ProcessingTrace::for($second->fresh()));
        $this->assertStringContainsString('joined', $steps->firstWhere(0, 'Critical alert, or malware on a server?')[1]);

        $first->incident->incidentCase->forceFill(['status' => CaseStatus::Resolved])->save();
        $third = $this->arrive($malware + ['detected_at' => $this->at(120)]);
        $this->assertNotSame($first->incident_id, $third->incident_id);
        $this->assertSame(2, IncidentCase::count());
    }

    public function test_r2_success_joins_the_incident_when_one_failure_is_already_in_it(): void
    {
        $failure = ['event_type' => 'auth_failure', 'username' => 'staff01', 'asset' => 'vpn-gw', 'source_ip' => '203.0.113.66'];
        foreach (range(0, 4) as $i) {
            $this->arrive($failure + ['detected_at' => $this->at($i)]);
        }
        $success = $this->arrive(['event_type' => 'auth_success', 'username' => 'staff01', 'asset' => 'vpn-gw', 'source_ip' => '203.0.113.66', 'detected_at' => $this->at(5, 30)]);

        $this->assertSame(RuleCode::R2, $success->correlation_rule);
        $this->assertSame(1, Incident::count());
        $this->assertSame(AlertSeverity::High, $success->incident->severity);
    }

    public function test_an_auto_case_does_not_swallow_a_different_or_played_down_problem(): void
    {
        $critical = ['severity' => 'critical', 'event_type' => 'other', 'asset' => 'app-srv-01'];
        $disk = $this->arrive($critical + ['title' => 'Disk failure']);
        $ransom = $this->arrive($critical + ['title' => 'Ransom note found']);
        $this->assertNotSame($disk->incident_id, $ransom->incident_id);

        $ransom->incident->incidentCase->forceFill(['severity' => 'low', 'severity_manual' => true])->save();
        $again = $this->arrive($critical + ['title' => 'Ransom note found', 'detected_at' => $this->at(60)]);
        $this->assertNotSame($ransom->incident_id, $again->incident_id);
        $this->assertSame(AlertSeverity::Critical, $again->incident->incidentCase->severity);
    }

    public function test_a_brute_force_inside_an_auto_case_still_escalates(): void
    {
        $from = ['username' => 'staff01', 'asset' => 'vpn-gw', 'source_ip' => '203.0.113.66'];
        $this->arrive(['event_type' => 'malware', 'asset_type' => 'server'] + $from);
        foreach (range(0, 4) as $i) {
            $this->arrive($from + ['event_type' => 'auth_failure', 'detected_at' => $this->at($i)]);
        }
        $this->arrive($from + ['event_type' => 'auth_success', 'detected_at' => $this->at(5, 30)]);

        $this->assertSame(AlertSeverity::High, Incident::sole()->severity);
    }

    public function test_one_mistyped_password_on_a_host_under_attack_does_not_escalate(): void
    {
        foreach (range(1, 5) as $i) {
            $this->arrive(['event_type' => 'auth_failure', 'username' => "guess{$i}", 'asset' => 'vpn-gw', 'source_ip' => "203.0.113.{$i}"]);
        }
        $user = ['username' => 'staff01', 'asset' => 'vpn-gw', 'source_ip' => '198.51.100.20'];
        $this->arrive($user + ['event_type' => 'auth_failure', 'detected_at' => $this->at(1)]);
        $this->arrive($user + ['event_type' => 'auth_success', 'detected_at' => $this->at(2)]);

        $this->assertSame(AlertSeverity::Low, Incident::sole()->severity);
    }

    public function test_hosts_differing_only_in_case_count_as_one_host(): void
    {
        foreach (['SRV-01', 'srv-01', 'Srv-01'] as $i => $asset) {
            $a = $this->arrive(['event_type' => 'web_attack', 'asset' => $asset, 'detected_at' => $this->at($i)]);
        }

        $this->assertSame('new', $a->status);
        $this->assertSame(0, Incident::count());
    }

    public function test_critical_alert_joins_the_open_incident_a_rule_matches(): void
    {
        $first = $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'port_scan']);
        $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'web_attack', 'detected_at' => $this->at(1)]);
        $critical = $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'web_attack', 'severity' => 'critical',
            'asset' => 'web-01', 'detected_at' => $this->at(2)]);

        $this->assertSame($first->fresh()->incident_id, $critical->incident_id);
        $this->assertSame(AlertSeverity::Critical, $critical->incident->severity);
        $this->assertSame(1, IncidentCase::count());
    }

    public function test_matching_alert_joins_the_open_incident_no_duplicate_case(): void
    {
        foreach (range(0, 3) as $i) {
            $last = $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'port_scan', 'asset' => 'host-x', 'detected_at' => $this->at($i)]);
        }

        $this->assertSame(1, Incident::count());
        $this->assertSame(1, IncidentCase::count());
        $this->assertSame(4, $last->incident->alerts()->count());
        $this->assertSame($last->incident_id, $last->incident->incidentCase->incident_id);

        // Opening the incident is logged once, as an automatic action.
        $logged = ActivityLog::where('event', AuditEvent::INCIDENT_CREATED)->get();
        $this->assertCount(1, $logged);
        $this->assertSame($last->incident_id, $logged[0]->subject_id);
        $this->assertSame($this->client->id, $logged[0]->client_id);
    }

    public function test_unmatched_alert_stays_new(): void
    {
        $alert = $this->arrive(['source_ip' => '203.0.113.10', 'severity' => 'high']);

        $this->assertSame('new', $alert->status);
        $this->assertNull($alert->incident_id);
        $this->assertNull($alert->correlation_rule);
        $this->assertSame(0, Incident::count());
    }

    public function test_whitelisted_alert_is_suppressed_and_creates_nothing(): void
    {
        $manager = User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create();
        $entry = app(WhitelistService::class)->add(['cidr' => '198.51.100.0/24', 'label' => 'Client vulnerability scanner',
            'client_id' => $this->client->id], $manager);
        $source = AlertSource::factory()->create(['client_id' => $this->client->id]);

        $items = [];
        foreach (range(0, 1) as $i) {
            // Critical, and twice from one IP: the whitelist still wins over auto-case and R1.
            $item = ['external_id' => 'scan-'.$i, 'severity' => 'critical', 'title' => 'Scan', 'event_type' => 'port_scan',
                'asset' => 'web-01', 'source_ip' => '198.51.100.5', 'detected_at' => $this->at($i)->toIso8601String()];
            [$data] = AlertPayload::check($item);
            $items[] = ['data' => $data, 'raw' => json_encode($item)];
        }
        $ids = app(AlertIngestor::class)->ingest($source, null, $items, AlertChannel::Api)->createdIds;

        foreach (Alert::findMany($ids) as $alert) {
            $this->assertSame('suppressed', $alert->status);
            $this->assertSame($entry->id, $alert->whitelist_entry_id);
            $this->assertNull($alert->incident_id);
        }
        $this->assertSame(0, Incident::count());
        $this->assertSame(0, IncidentCase::count());
    }

    public function test_disabled_rule_does_not_fire(): void
    {
        $this->setRule('R1', ['enabled' => false]);

        $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'port_scan']);
        $second = $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'port_scan', 'detected_at' => $this->at(1)]);

        $this->assertSame('new', $second->status);
        $this->assertSame(0, Incident::count());
    }

    public function test_thresholds_and_windows_come_from_settings(): void
    {
        $this->setRule('R1', ['threshold' => 3, 'window_minutes' => 5]);

        // Three alerts, but never three within five minutes.
        foreach ([0, 3, 6] as $minute) {
            $alert = $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'port_scan', 'asset' => 'host-y', 'detected_at' => $this->at($minute)]);
        }
        $this->assertSame('new', $alert->status);

        // Two within five minutes are not enough any more; the third is.
        $this->arrive(['source_ip' => '198.51.100.20', 'event_type' => 'web_attack', 'asset' => 'host-z']);
        $two = $this->arrive(['source_ip' => '198.51.100.20', 'event_type' => 'web_attack', 'asset' => 'host-z', 'detected_at' => $this->at(1)]);
        $this->assertSame('new', $two->status);
        $three = $this->arrive(['source_ip' => '198.51.100.20', 'event_type' => 'web_attack', 'asset' => 'host-z', 'detected_at' => $this->at(5)]);
        $this->assertSame(RuleCode::R1, $three->correlation_rule);
        $this->assertSame(3, $three->incident->alerts()->count());
    }

    public function test_rules_never_group_alerts_of_different_clients(): void
    {
        $clientB = Client::factory()->create(['code' => 'CLB']);
        $same = ['source_ip' => '203.0.113.10', 'event_type' => 'web_attack', 'asset' => 'web-01', 'source_tool' => 'WAF'];

        $a1 = $this->arrive($same);
        $b1 = $this->arrive($same + ['detected_at' => $this->at(1)], $clientB);
        $this->assertSame('new', $b1->status, 'Same IP, asset and event, but another client');

        // Three hosts with the same event, split across clients: no R4 either.
        $this->arrive(['event_type' => 'web_attack', 'asset' => 'web-02', 'detected_at' => $this->at(2)], $clientB);
        $this->assertSame(0, Incident::count());

        $a2 = $this->arrive($same + ['detected_at' => $this->at(3)]);
        $incident = $a2->incident;
        $this->assertSame($this->client->id, $incident->client_id);
        $this->assertSame([$a1->id, $a2->id], $incident->alerts()->orderBy('id')->pluck('id')->all());
        $this->assertNull($b1->fresh()->incident_id);
        $this->assertSame($this->client->id, $incident->incidentCase->client_id);

        // Internal platform alerts (no client) form their own group, never mixed with a client's.
        $internal = ['client_id' => null, 'channel' => 'system', 'source_tool' => 'SOC Platform', 'source_ip' => '203.0.113.10',
            'event_type' => 'account_lockout', 'asset' => 'SOC platform'];
        $i1 = Alert::factory()->create($internal + ['detected_at' => $this->at(4), 'received_at' => $this->at(4)]);
        app(CorrelationEngine::class)->process($i1);
        $this->assertSame('new', $i1->fresh()->status);
        $i2 = Alert::factory()->create($internal + ['detected_at' => $this->at(5), 'received_at' => $this->at(5)]);
        app(CorrelationEngine::class)->process($i2);

        $platform = $i2->fresh()->incident;
        $this->assertNull($platform->client_id);
        $this->assertSame([$i1->id, $i2->id], $platform->alerts()->orderBy('id')->pluck('id')->all());
        $this->assertNull($platform->incidentCase->client_id);
        $this->assertSame(2, $incident->alerts()->count());
    }

    public function test_windows_use_detected_time_not_received_time(): void
    {
        // Received an hour late, but it happened ten minutes after the first: it groups.
        $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'port_scan', 'received_at' => $this->at(0)]);
        $late = $this->arrive(['source_ip' => '203.0.113.10', 'event_type' => 'port_scan',
            'detected_at' => $this->at(10), 'received_at' => $this->at(70)]);
        $this->assertSame(RuleCode::R1, $late->correlation_rule);

        // Received five minutes after the first, but it happened forty minutes later: it does not.
        $this->arrive(['source_ip' => '198.51.100.20', 'event_type' => 'web_attack', 'received_at' => $this->at(0)]);
        $apart = $this->arrive(['source_ip' => '198.51.100.20', 'event_type' => 'firewall_block',
            'detected_at' => $this->at(40), 'received_at' => $this->at(5)]);
        $this->assertSame('new', $apart->status);
        $this->assertSame(1, Incident::count());
    }

    public function test_correlation_locks_the_client_first(): void
    {
        $alert = $this->alert(['source_ip' => '203.0.113.10']);

        DB::enableQueryLog();
        app(CorrelationEngine::class)->process($alert);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $first = $queries[0] ?? '';
        $this->assertMatchesRegularExpression('/^select .* from `clients` where .* for update$/i', $first);

        // Platform alerts have no client row: the internal source row is the lock instead.
        $internal = Alert::factory()->internal()->create(['source_ip' => '203.0.113.10', 'detected_at' => $this->t0]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(CorrelationEngine::class)->process($internal);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        // Its id is looked up without a lock, then the row is locked by primary key (final review F4),
        // still before anything reads an alert.
        $lockAt = collect($queries)->search(fn ($q) => str_ends_with($q, 'for update'));
        $this->assertNotFalse($lockAt);
        $this->assertMatchesRegularExpression('/^select .* from `alert_sources` where `alert_sources`.`id` = \? .*for update$/i', $queries[$lockAt]);
        foreach (array_slice($queries, 0, $lockAt) as $before) {
            $this->assertStringNotContainsString('`alerts`', $before);
        }
    }

    public function test_incident_severity_is_the_highest_alert(): void
    {
        $same = ['source_ip' => '203.0.113.10', 'event_type' => 'port_scan', 'asset' => 'host-x'];
        $this->arrive($same + ['severity' => 'low']);
        $this->arrive($same + ['severity' => 'medium', 'detected_at' => $this->at(1)]);
        $incident = Incident::sole();
        $this->assertSame(AlertSeverity::Medium, $incident->severity);

        $this->arrive($same + ['severity' => 'high', 'detected_at' => $this->at(2)]);
        $this->arrive($same + ['severity' => 'low', 'detected_at' => $this->at(3)]);

        $incident->refresh();
        $this->assertSame(AlertSeverity::High, $incident->severity);
        $this->assertSame(AlertSeverity::High, $incident->incidentCase->severity);
        $this->assertSame(IncidentStatus::Open, $incident->status);
        $this->assertEquals($this->at(0), $incident->first_seen_at);
        $this->assertEquals($this->at(3), $incident->last_seen_at);
    }

    public function test_a_correlation_failure_keeps_the_alert_and_leaves_it_new(): void
    {
        Exceptions::fake();
        $this->mock(CorrelationEngine::class)->shouldReceive('process')->andThrow(new RuntimeException('correlation broke'));

        $source = AlertSource::factory()->create(['client_id' => $this->client->id]);
        $item = ['external_id' => 'x-1', 'severity' => 'critical', 'title' => 'Ransomware', 'event_type' => 'malware',
            'asset' => 'file-srv', 'asset_type' => 'server', 'detected_at' => $this->t0->toIso8601String()];
        [$data] = AlertPayload::check($item);

        $result = app(AlertIngestor::class)->ingest($source, null, [['data' => $data, 'raw' => json_encode($item)]], AlertChannel::Api);

        $this->assertCount(1, $result->createdIds);
        $this->assertSame('new', Alert::findOrFail($result->createdIds[0])->status);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'correlation broke');
    }

    public function test_automatic_escalation_is_written_to_the_case_trail(): void
    {
        // FR-10: the case history must show every severity change, including the one correlation makes itself.
        $failure = ['event_type' => 'auth_failure', 'username' => 'staff01', 'asset' => 'vpn-gw', 'source_ip' => '203.0.113.66'];
        foreach (range(0, 4) as $i) {
            $this->arrive($failure + ['detected_at' => $this->at($i)]);
        }
        $this->arrive(['event_type' => 'auth_success', 'username' => 'staff01', 'asset' => 'vpn-gw',
            'source_ip' => '203.0.113.66', 'detected_at' => $this->at(5)]);

        $case = Incident::sole()->incidentCase;
        $row = ActivityLog::where('event', AuditEvent::CASE_SEVERITY_CHANGED)
            ->where('subject_id', $case->id)->sole();

        $this->assertTrue($row->properties['automatic']);
        $this->assertSame(['from' => 'low', 'to' => 'high'], $row->properties['severity']);
    }

    public function test_r2_counts_failures_on_one_host_across_accounts(): void
    {
        // Wireframe 08: "Failed logins on one account or host". Each attempt uses another username and IP.
        foreach (range(0, 4) as $i) {
            $this->arrive(['event_type' => 'auth_failure', 'username' => "user{$i}", 'asset' => 'app-srv-01',
                'source_ip' => '203.0.113.'.(10 + $i), 'detected_at' => $this->at($i)]);
        }

        $incident = Incident::sole();
        $this->assertSame(RuleCode::R2, $incident->rule);
        $this->assertSame('Brute force against app-srv-01', $incident->title);
    }

    public function test_a_batch_stored_before_correlation_still_escalates(): void
    {
        // A port scan, five failures and a success from one IP, all stored first (one API request) and
        // correlated afterwards: R1 groups the lot on the first alert, and R2 must still see the rest.
        $ip = ['source_ip' => '203.0.113.66', 'asset' => 'app-srv-01'];
        $batch = [$this->alert(['event_type' => 'port_scan', 'detected_at' => $this->at(0)] + $ip)];
        foreach (range(0, 4) as $i) {
            $batch[] = $this->alert(['event_type' => 'auth_failure', 'username' => "user{$i}", 'detected_at' => $this->at(1, $i * 20)] + $ip);
        }
        $batch[] = $success = $this->alert(['event_type' => 'auth_success', 'username' => 'user2', 'detected_at' => $this->at(3)] + $ip);

        foreach ($batch as $alert) {
            app(CorrelationEngine::class)->process($alert);
        }

        $incident = Incident::sole();
        $this->assertSame(RuleCode::R2, $incident->rule);
        $this->assertSame(AlertSeverity::High, $incident->severity);
        $this->assertSame(AlertSeverity::High, $incident->incidentCase->severity);
        $this->assertSame(RuleCode::R2, $success->fresh()->correlation_rule);
        $this->assertSame(7, $incident->alerts()->count());
    }
}
