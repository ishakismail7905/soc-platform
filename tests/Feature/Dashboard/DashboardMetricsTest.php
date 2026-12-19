<?php

namespace Tests\Feature\Dashboard;

use App\Enums\AlertEventType;
use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TargetFlag;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\DashboardMetrics;
use App\Support\ClientFilter;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The numbers behind the dashboards (FR-15, Plan 5 Task 1). Every figure starts from the shared
 * visibleTo scope (FR-14), narrowed further by the optional "Client: All" filter (D-6).
 */
class DashboardMetricsTest extends TestCase
{
    private Client $clientA;

    private Client $clientB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-08 14:52', 'Asia/Kuala_Lumpur'));
        $this->clientA = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->clientB = Client::factory()->create(['code' => 'CLB', 'name' => 'Client B']);
    }

    /** Review Focus 3: an analyst's numbers and a filtered manager's numbers never include another client. */
    public function test_metrics_are_scoped_to_visible_clients(): void
    {
        $this->alerts($this->clientA, 3, ['source_ip' => '203.0.113.45']);
        $this->alerts($this->clientB, 5, ['source_ip' => '198.51.100.7', 'asset' => 'vpn-gw-01']);
        Alert::factory()->internal()->create(['source_ip' => '192.0.2.10']);
        $this->openCase($this->clientA, AlertSeverity::Critical);
        $this->openCase($this->clientB, AlertSeverity::High, ['ack_flag' => TargetFlag::Breached]);
        $this->openCase($this->clientB, AlertSeverity::Low, ['resolve_flag' => TargetFlag::Near]);
        $this->openCase(null, AlertSeverity::Medium);

        $analyst = User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA)->create();
        $mine = new DashboardMetrics($analyst);
        $this->assertSame(3, $mine->alertsLast24h()['alerts']);
        $this->assertSame(['critical' => 1, 'high' => 0, 'medium' => 0, 'low' => 0, 'total' => 1], $mine->openCasesBySeverity());
        $this->assertSame(['near' => 0, 'breached' => 0], $mine->targetCounts());
        $this->assertSame(['203.0.113.45'], array_column($mine->topSourceIps(), 'label'));
        $this->assertSame(['Client A'], array_column($mine->topClients(), 'label'));
        $this->assertSame([], $mine->casesNeedingAttention()->all());

        // A client filter the analyst cannot see (forged session, stale value) is ignored, never widened.
        $forged = new DashboardMetrics($analyst, $this->clientB->id);
        $this->assertSame(0, $forged->alertsLast24h()['alerts']);
        $this->assertSame(0, $forged->openCasesBySeverity()['total']);

        $manager = User::factory()->withRole(Role::ItManager)->create();
        $all = new DashboardMetrics($manager);
        $this->assertSame(9, $all->alertsLast24h()['alerts']); // A, B and the internal alert
        $this->assertSame(4, $all->openCasesBySeverity()['total']);
        $this->assertSame(['near' => 1, 'breached' => 1], $all->targetCounts());

        $onlyB = new DashboardMetrics($manager, $this->clientB->id);
        $this->assertSame(5, $onlyB->alertsLast24h()['alerts']);
        $this->assertSame(['critical' => 0, 'high' => 1, 'medium' => 0, 'low' => 1, 'total' => 2], $onlyB->openCasesBySeverity());
        $this->assertSame(['198.51.100.7'], array_column($onlyB->topSourceIps(), 'label'));
        $this->assertSame(['vpn-gw-01'], array_column($onlyB->topAssets(), 'label'));
        $this->assertCount(2, $onlyB->casesNeedingAttention());
        $this->assertSame(5, array_sum($onlyB->alertVolume('24h')['alerts']));
    }

    /**
     * D-5: MTTA = mean(acknowledged_at - timers_started_at), MTTR = mean(resolved_at - timers_started_at),
     * over cases opened in the last 7 days. Cases not yet acknowledged / resolved are left out, not counted as 0.
     */
    public function test_mtta_mttr(): void
    {
        $aiman = User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA)->create(['name' => 'Aiman R.']);
        $farah = User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA, $this->clientB)->create(['name' => 'Farah N.']);
        User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientB)->create(['name' => 'Hafiz M.']);

        $start = now()->subDays(2);
        // Aiman: acknowledged after 10 and 20 minutes, one resolved after 6 hours.
        $this->openCase($this->clientA, AlertSeverity::High, ['assigned_to' => $aiman->id, 'status' => CaseStatus::Resolved,
            'opened_at' => $start, 'acknowledged_at' => $start->copy()->addMinutes(10), 'resolved_at' => $start->copy()->addHours(6)]);
        $this->openCase($this->clientA, AlertSeverity::High, ['assigned_to' => $aiman->id, 'status' => CaseStatus::InProgress,
            'opened_at' => $start, 'acknowledged_at' => $start->copy()->addMinutes(20)]);
        $this->openCase($this->clientA, AlertSeverity::Low, ['assigned_to' => $aiman->id, 'opened_at' => $start]);
        // Farah: one case on Client B acknowledged after 30 minutes, resolved after 2 hours.
        $this->openCase($this->clientB, AlertSeverity::Medium, ['assigned_to' => $farah->id, 'status' => CaseStatus::Closed,
            'opened_at' => $start, 'acknowledged_at' => $start->copy()->addMinutes(30), 'resolved_at' => $start->copy()->addHours(2)]);
        // Reopened: the clock counts from the reopen (timers_started_at), not the first opening.
        $reopened = $start->copy()->addHours(10);
        $this->openCase($this->clientB, AlertSeverity::Medium, ['assigned_to' => $farah->id, 'status' => CaseStatus::InProgress,
            'opened_at' => $start, 'timers_started_at' => $reopened, 'acknowledged_at' => $reopened->copy()->addMinutes(10)]);
        // Opened 8 days ago: outside the 7-day window.
        $old = now()->subDays(8);
        $this->openCase($this->clientA, AlertSeverity::High, ['assigned_to' => $aiman->id, 'status' => CaseStatus::Closed,
            'opened_at' => $old, 'acknowledged_at' => $old->copy()->addDays(1), 'resolved_at' => $old->copy()->addDays(2)]);

        $manager = User::factory()->withRole(Role::ItManager)->create();
        $overall = (new DashboardMetrics($manager))->responseTimes();
        $this->assertEqualsWithDelta((10 + 20 + 30 + 10) / 4 * 60, $overall['mtta'], 0.01);
        $this->assertEqualsWithDelta((6 + 2) / 2 * 3600, $overall['mttr'], 0.01);
        $this->assertSame('18 min', DashboardMetrics::duration($overall['mtta']));
        $this->assertSame('4 h', DashboardMetrics::duration($overall['mttr']));
        $this->assertSame('—', DashboardMetrics::duration(null));

        $workload = collect((new DashboardMetrics($manager))->analystWorkload())->keyBy('name');
        $this->assertSame(['Aiman R.', 'Farah N.', 'Hafiz M.'], $workload->keys()->all());
        $this->assertSame([1, 1], [$workload['Aiman R.']['open'], $workload['Aiman R.']['in_progress']]);
        $this->assertEqualsWithDelta(15 * 60, $workload['Aiman R.']['mtta'], 0.01);
        $this->assertEqualsWithDelta(6 * 3600, $workload['Aiman R.']['mttr'], 0.01);
        $this->assertEqualsWithDelta(20 * 60, $workload['Farah N.']['mtta'], 0.01);
        $this->assertSame([0, 0, null], [$workload['Hafiz M.']['open'], $workload['Hafiz M.']['in_progress'], $workload['Hafiz M.']['mtta']]);

        // Filtered to Client A: only analysts of Client A, and only Client A's cases in their numbers.
        $onlyA = collect((new DashboardMetrics($manager, $this->clientA->id))->analystWorkload())->keyBy('name');
        $this->assertSame(['Aiman R.', 'Farah N.'], $onlyA->keys()->all());
        $this->assertNull($onlyA['Farah N.']['mtta']);
    }

    public function test_alert_volume_series(): void
    {
        // 24 h: one bucket per hour, oldest first, ending with the current hour (14:00 MYT).
        $this->alerts($this->clientA, 2, ['received_at' => now()->setTime(14, 5)]);
        $this->alerts($this->clientA, 1, ['received_at' => now()->setTime(9, 59)]);
        $this->alerts($this->clientA, 4, ['received_at' => now()->subDay()->setTime(15, 30)]); // first bucket
        $this->alerts($this->clientA, 1, ['received_at' => now()->subDay()->setTime(14, 30)]); // too old for 24 h
        Incident::factory()->forClient($this->clientA)->create(['created_at' => now()->setTime(9, 10)]);
        Incident::factory()->forClient($this->clientB)->create(['created_at' => now()->setTime(9, 20)]);

        $analyst = User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA)->create();
        $day = (new DashboardMetrics($analyst))->alertVolume('24h');
        $this->assertCount(24, $day['labels']);
        $this->assertSame(['15:00', '14:00'], [$day['labels'][0], $day['labels'][23]]);
        $this->assertSame([4, 1, 2], [$day['alerts'][0], $day['alerts'][18], $day['alerts'][23]]);
        $this->assertSame(7, array_sum($day['alerts']));
        $this->assertSame(1, $day['incidents'][18]); // Client B's incident is not counted
        $this->assertSame(1, array_sum($day['incidents']));

        // 7 days: one bucket per calendar day (MYT), today last.
        $this->alerts($this->clientA, 3, ['received_at' => now()->subDays(6)->setTime(0, 1)]);
        $this->alerts($this->clientA, 9, ['received_at' => now()->subDays(7)->setTime(23, 59)]); // too old
        $week = (new DashboardMetrics($analyst))->alertVolume('7d');
        $this->assertCount(7, $week['labels']);
        $this->assertSame(['Mon 2 Nov', 'Sun 8 Nov'], [$week['labels'][0], $week['labels'][6]]);
        $this->assertSame([3, 5, 3], [$week['alerts'][0], $week['alerts'][5], $week['alerts'][6]]);
        $this->assertSame(1, $week['incidents'][6]);
    }

    public function test_alerts_last_24h_counts_the_incidents_they_formed_and_top_lists(): void
    {
        $incident = Incident::factory()->forClient($this->clientA)->create();
        $this->alerts($this->clientA, 3, ['incident_id' => $incident->id, 'status' => 'linked', 'event_type' => AlertEventType::AuthFailure, 'source_ip' => '203.0.113.45']);
        $this->alerts($this->clientA, 2, ['event_type' => AlertEventType::PortScan, 'source_ip' => '198.51.100.7']);

        $metrics = new DashboardMetrics(User::factory()->withRole(Role::ItManager)->create());
        $this->assertSame(['alerts' => 5, 'incidents' => 1], $metrics->alertsLast24h());
        $this->assertSame(['Failed login', 'Port scan'], array_column($metrics->topEventTypes(), 'label'));
        $this->assertSame([3, 2], array_column($metrics->topEventTypes(), 'count'));
        $this->assertSame(['203.0.113.45', '198.51.100.7'], array_column($metrics->topSourceIps(), 'label'));
        $this->assertSame([3, 2], array_column($metrics->topSourceIps(), 'count'));
    }

    /** D-6: the chip is for all-client roles, and only accepts a client the user can see. */
    public function test_client_filter_only_accepts_visible_clients(): void
    {
        $manager = $this->actingAsRole(Role::ItManager);

        $this->post(route('dashboard.client-filter'), ['client_id' => $this->clientB->id])
            ->assertRedirect(route('dashboard'))->assertSessionHas(ClientFilter::SESSION_KEY, $this->clientB->id);
        $this->assertSame($this->clientB->id, ClientFilter::currentId($manager));

        foreach (['999999', 'abc', '1 or 1=1'] as $bad) {
            $this->post(route('dashboard.client-filter'), ['client_id' => $bad])->assertSessionHasErrors('client_id');
        }
        $this->assertSame($this->clientB->id, session(ClientFilter::SESSION_KEY)); // unchanged by refused input

        // "All clients" clears it.
        $this->post(route('dashboard.client-filter'), ['client_id' => ''])->assertRedirect(route('dashboard'))
            ->assertSessionMissing(ClientFilter::SESSION_KEY);
        $this->assertNull(ClientFilter::currentId($manager));

        // State changes need CSRF: a GET does not exist.
        $this->get('/dashboard/client-filter')->assertStatus(405);

        // Roles limited to their own clients do not get the chip and cannot set it.
        $analyst = $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);
        $this->post(route('dashboard.client-filter'), ['client_id' => $this->clientA->id])->assertForbidden();
        $this->actingAsRole(Role::Auditor);
        $this->post(route('dashboard.client-filter'), ['client_id' => $this->clientA->id])->assertForbidden();

        // A value left in the session for someone who may no longer use it is ignored (fail closed).
        session([ClientFilter::SESSION_KEY => $this->clientB->id]);
        $this->assertNull(ClientFilter::currentId($analyst));
    }

    public function test_client_chip_shown_to_all_client_roles_on_the_dashboard(): void
    {
        $this->actingAsRole(Role::ItManager);
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('Client: All')
            ->assertSee('action="'.route('dashboard.client-filter').'"', false)
            ->assertSee('Client A')->assertSee('Client B');

        $this->post(route('dashboard.client-filter'), ['client_id' => $this->clientA->id]);
        $this->get(route('dashboard'))->assertOk()->assertSee('assigned=all&amp;client_id='.$this->clientA->id, false)->assertSee('Client: Client A');

        // Lists keep their own URL filter, so the chip is not offered there (Plan 5 ruling).
        $this->get(route('alerts.index'))->assertOk()->assertDontSee('Client: Client A');

        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Client: All')
            ->assertDontSee(route('dashboard.client-filter'));
    }

    private function alerts(?Client $client, int $count, array $attributes = []): void
    {
        Alert::factory()->count($count)->create($attributes + ['client_id' => $client?->id, 'received_at' => now()->subHour()]);
    }

    private function openCase(?Client $client, AlertSeverity $severity, array $attributes = []): IncidentCase
    {
        $incident = Incident::factory()->create(['client_id' => $client?->id, 'severity' => $severity]);

        return IncidentCase::factory()->forIncident($incident)->create($attributes + ['opened_at' => now()->subHour()]);
    }
}
