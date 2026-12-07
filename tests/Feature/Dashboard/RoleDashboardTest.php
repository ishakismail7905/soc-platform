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
use App\Support\ClientFilter;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The role dashboards (FR-15, Plan 5 Task 2): the IT Manager and Super Admin dashboard
 * (wireframe 03) and the analyst's My Workspace (wireframe 04).
 */
class RoleDashboardTest extends TestCase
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

    public function test_manager_dashboard_tiles(): void
    {
        $aiman = $this->analyst('Aiman R.', $this->clientA);
        $this->makeCase($this->clientA, AlertSeverity::Critical, ['ack_flag' => TargetFlag::Breached]);
        $this->makeCase($this->clientA, AlertSeverity::High, ['resolve_flag' => TargetFlag::Near, 'status' => CaseStatus::InProgress]);
        $this->makeCase($this->clientB, AlertSeverity::High);
        $this->makeCase($this->clientB, AlertSeverity::Low, ['status' => CaseStatus::Closed]);
        $start = now()->subDay();
        $this->makeCase($this->clientA, AlertSeverity::Medium, ['assigned_to' => $aiman->id, 'status' => CaseStatus::Resolved,
            'opened_at' => $start, 'acknowledged_at' => $start->copy()->addMinutes(12), 'resolved_at' => $start->copy()->addHours(6)->addMinutes(24)]);
        $incident = Incident::factory()->forClient($this->clientA)->create();
        Alert::factory()->count(3)->forClient($this->clientA)->create(['incident_id' => $incident->id, 'status' => 'linked']);
        Alert::factory()->count(2)->forClient($this->clientB)->create();

        $this->actingAsRole(Role::ItManager);
        $this->get(route('dashboard'))->assertOk()
            ->assertViewIs('dashboard.internal')
            ->assertSeeInOrder(['Open cases', '3', '1 Crit · 2 High · 0 Med · 0 Low'])
            ->assertSeeInOrder(['Near / breached target', '1 / 1'])
            ->assertSeeInOrder(['Alerts (24 h)', '5', 'grouped into 1 incident'])
            ->assertSeeInOrder(['MTTA', '12 min', 'last 7 days'])
            ->assertSeeInOrder(['MTTR', '6.4 h', 'last 7 days']);

        // Super Admin gets the same dashboard.
        $this->actingAsRole(Role::SuperAdmin);
        $this->get(route('dashboard'))->assertOk()->assertViewIs('dashboard.internal')->assertSee('Analyst workload');
    }

    public function test_manager_dashboard_lists(): void
    {
        $aiman = $this->analyst('Aiman R.', $this->clientA);
        $farah = $this->analyst('Farah N.', $this->clientB);
        $breached = $this->makeCase($this->clientA, AlertSeverity::Critical, ['ack_flag' => TargetFlag::Breached, 'assigned_to' => $aiman->id]);
        $near = $this->makeCase($this->clientB, AlertSeverity::Medium, ['resolve_flag' => TargetFlag::Near, 'status' => CaseStatus::InProgress,
            'assigned_to' => $farah->id, 'acknowledged_at' => now()->subMinutes(30)]);
        $calm = $this->makeCase($this->clientB, AlertSeverity::High);
        Alert::factory()->count(3)->forClient($this->clientA)->create(['source_ip' => '203.0.113.45', 'event_type' => AlertEventType::AuthFailure, 'asset' => 'vpn-gw-01']);
        Alert::factory()->count(2)->forClient($this->clientB)->create(['source_ip' => '198.51.100.7', 'event_type' => AlertEventType::PortScan]);

        $this->actingAsRole(Role::ItManager);
        $page = $this->get(route('dashboard'))->assertOk()
            ->assertSee('Cases near or past response target')
            ->assertSeeInOrder([$breached->reference(), 'CRITICAL', 'Client A', 'Aiman R.', 'ACK BREACHED', 'Open'])
            ->assertSeeInOrder([$near->reference(), 'MEDIUM', 'Client B', 'Farah N.', 'In Progress'])
            ->assertSeeInOrder(['Analyst workload', 'Aiman R.', '1', '0', 'Farah N.', '0', '1'])
            ->assertSeeInOrder(['Top source IPs', '203.0.113.45', '3', '198.51.100.7', '2'])
            ->assertSeeInOrder(['Top event types', 'Failed login', '3', 'Port scan', '2'])
            ->assertSeeInOrder(['Most affected clients / assets', 'Client A', '3', 'Client B', '2', 'vpn-gw-01', '3'])
            ->assertSee(route('cases.show', $breached->id));

        // The calm case is not in the near/past table (it only appears nowhere on this page).
        $this->assertStringNotContainsString(route('cases.show', $calm->id).'"', $page->getContent());
    }

    public function test_dashboard_honours_the_client_filter(): void
    {
        $a = $this->makeCase($this->clientA, AlertSeverity::Critical, ['ack_flag' => TargetFlag::Breached]);
        $b = $this->makeCase($this->clientB, AlertSeverity::High, ['ack_flag' => TargetFlag::Breached]);
        Alert::factory()->forClient($this->clientA)->create(['source_ip' => '203.0.113.45']);
        Alert::factory()->forClient($this->clientB)->create(['source_ip' => '198.51.100.7']);

        $this->actingAsRole(Role::ItManager);
        $this->withSession([ClientFilter::SESSION_KEY => $this->clientB->id]);

        $html = $this->get(route('dashboard'))->assertOk()
            ->assertSee('Client: Client B')
            ->assertSee('Showing Client B only')
            ->assertSee('198.51.100.7')->assertDontSee('203.0.113.45')
            ->getContent();

        // The table follows the filter; the escalation banner above it (Sprint 4) is about every case and stays.
        $table = substr($html, strpos($html, 'Cases near or past response target'));
        $this->assertStringContainsString($b->reference(), $table);
        $this->assertStringNotContainsString($a->reference().'<', $table);
    }

    public function test_charts_use_json_data_blocks_and_no_inline_script(): void
    {
        config(['soc.csp_enabled' => true]);
        Alert::factory()->count(2)->forClient($this->clientA)->create(['received_at' => now()->subMinutes(10)]);
        $this->makeCase($this->clientA, AlertSeverity::High);

        $this->actingAsRole(Role::ItManager);
        $response = $this->get(route('dashboard', ['range' => '24h']))->assertOk();
        $this->assertStringContainsString("script-src 'self'", $response->headers->get('Content-Security-Policy'));
        $html = $response->getContent();

        $this->assertNoInlineCode($html);
        $this->assertMatchesRegularExpression('/<canvas[^>]+data-chart="alert-volume"[^>]+data-chart-source="chart-alert-volume"/', $html);
        $this->assertMatchesRegularExpression('/<canvas[^>]+data-chart="severity"[^>]+data-chart-source="chart-severity"/', $html);

        $volume = $this->dataBlock($html, 'chart-alert-volume');
        $this->assertSame('24h', $volume['range']);
        $this->assertCount(24, $volume['labels']);
        $this->assertSame(2, array_sum($volume['alerts']));
        $this->assertSame(['labels' => ['Critical', 'High', 'Medium', 'Low'], 'values' => [0, 1, 0, 0]], $this->dataBlock($html, 'chart-severity'));

        // Default and unknown ranges fall back to 7 days; the toggle is two plain links.
        $this->assertSame('7d', $this->dataBlock($this->get(route('dashboard'))->getContent(), 'chart-alert-volume')['range']);
        $html = $this->get(route('dashboard', ['range' => '<script>']))->assertOk()->getContent();
        $this->assertSame('7d', $this->dataBlock($html, 'chart-alert-volume')['range']);
        $this->assertStringContainsString('href="'.route('dashboard', ['range' => '24h']).'"', $html);

        // The numbers behind the chart are also on the page as text.
        $this->get(route('dashboard', ['range' => '24h']))->assertSee('Numbers behind this chart')->assertSeeInOrder(['14:00', '2', '0']);
    }

    public function test_my_workspace(): void
    {
        $aiman = $this->analyst('Aiman R.', $this->clientA);
        $farah = $this->analyst('Farah N.', $this->clientA);
        // Resolution due later than the other in-progress case's, so it sorts after it.
        $later = $this->makeCase($this->clientA, AlertSeverity::Medium, ['assigned_to' => $aiman->id, 'status' => CaseStatus::InProgress,
            'title' => 'Port scan across 4 hosts', 'acknowledged_at' => now()->subHour(), 'ack_due_at' => now()->subHours(2), 'resolve_due_at' => now()->addDays(2)]);
        $sooner = $this->makeCase($this->clientA, AlertSeverity::Critical, ['assigned_to' => $aiman->id, 'status' => CaseStatus::InProgress,
            'title' => 'Malware detected on file server', 'acknowledged_at' => now()->subHour(), 'ack_due_at' => now()->subHours(2), 'resolve_due_at' => now()->addHours(3)]);
        $waiting = $this->makeCase($this->clientA, AlertSeverity::Critical, ['assigned_to' => $aiman->id,
            'title' => 'Brute force then successful login - VPN gateway', 'ack_due_at' => now()->subMinutes(5), 'resolve_due_at' => now()->addHours(4)]);
        $this->makeCase($this->clientA, AlertSeverity::Low, ['assigned_to' => $aiman->id, 'status' => CaseStatus::Resolved,
            'acknowledged_at' => now()->subDay(), 'resolved_at' => now()->subHours(3)]);
        $this->makeCase($this->clientA, AlertSeverity::Low, ['assigned_to' => $aiman->id, 'status' => CaseStatus::Closed,
            'acknowledged_at' => now()->subDays(9), 'resolved_at' => now()->subDays(8)]); // last week
        $notMine = $this->makeCase($this->clientA, AlertSeverity::High, ['assigned_to' => $farah->id, 'title' => 'Farah only case']);

        $new = Alert::factory()->forClient($this->clientA)->create(['source_tool' => 'Firewall-01', 'event_type' => AlertEventType::PortScan,
            'severity' => AlertSeverity::Low, 'received_at' => now()->setTime(14, 21)]);
        $linked = Alert::factory()->forClient($this->clientA)->create(['status' => 'linked',
            'incident_id' => Incident::factory()->forClient($this->clientA)->create()->id]);
        $foreign = Alert::factory()->forClient($this->clientB)->create();
        $suppressed = Alert::factory()->forClient($this->clientA)->create(['status' => 'suppressed']);

        $this->actingAs($aiman);
        $page = $this->get(route('dashboard'))->assertOk()
            ->assertViewIs('dashboard.workspace')
            ->assertSee('My Workspace')
            ->assertSeeInOrder(['My open cases', '3'])
            ->assertSeeInOrder(['Waiting for my acknowledgement', '1', 'Critical · ACK BREACHED'])
            ->assertSeeInOrder(['Triage queue (my clients)', '1', 'New alerts, no rule matched'])
            ->assertSeeInOrder(['Resolved this week', '1'])
            ->assertSeeInOrder(['My assigned cases', $waiting->reference(), $sooner->reference(), $later->reference()])
            ->assertSee('Brute force then successful login - VPN gateway')
            ->assertSee('Resolve in 3 h')
            ->assertSee('action="'.route('cases.acknowledge', $waiting->id).'"', false)
            ->assertDontSee('action="'.route('cases.acknowledge', $sooner->id).'"', false)
            ->assertSee('href="'.route('cases.show', $sooner->id).'"', false)
            ->assertDontSee($notMine->reference())->assertDontSee('Farah only case')
            ->assertSeeInOrder(['Triage queue: unmatched New alerts for my clients', $new->reference(), '14:21', 'Firewall-01', 'Port scan', 'LOW', 'New'])
            ->assertSee('href="'.route('alerts.show', $new->id).'"', false)
            ->assertSee('href="'.route('alerts.index').'"', false);

        foreach ([$linked, $foreign, $suppressed] as $other) {
            $page->assertDontSee($other->reference());
        }

        // The Acknowledge button works from here and comes back to the workspace.
        $this->from(route('dashboard'))->post(route('cases.acknowledge', $waiting->id))->assertRedirect(route('dashboard'));
        $this->assertSame(CaseStatus::InProgress, $waiting->fresh()->status);

        $this->assertNoInlineCode($this->get(route('dashboard'))->getContent());
    }

    public function test_auditor_and_client_viewer_keep_their_landing_pages(): void
    {
        $this->actingAsRole(Role::Auditor);
        $this->get(route('dashboard'))->assertRedirect(route('audit.index'));

        $this->actingAsRole(Role::ClientViewer, [$this->clientA]);
        $this->get(route('dashboard'))->assertOk()->assertViewIs('dashboard.client');
    }

    private function assertNoInlineCode(string $html): void
    {
        preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/is', $html, $scripts, PREG_SET_ORDER);
        foreach ($scripts as [$tag, $attributes, $body]) {
            $isData = str_contains($attributes, 'type="application/json"');
            $isExternal = str_contains($attributes, 'src=') && trim($body) === '';
            $this->assertTrue($isData || $isExternal, "Inline script found: {$tag}");
        }
        $this->assertDoesNotMatchRegularExpression('/\sstyle="/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<[^>]+\son[a-z]+="/i', $html);
    }

    private function dataBlock(string $html, string $id): array
    {
        $this->assertMatchesRegularExpression('/<script type="application\/json" id="'.$id.'">(.*?)<\/script>/s', $html);
        preg_match('/<script type="application\/json" id="'.$id.'">(.*?)<\/script>/s', $html, $m);

        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function analyst(string $name, Client ...$clients): User
    {
        return User::factory()->withRole(Role::SocAnalyst)->forClients(...$clients)->twoFactorConfirmed()->create(['name' => $name]);
    }

    private function makeCase(Client $client, AlertSeverity $severity, array $attributes = []): IncidentCase
    {
        $incident = Incident::factory()->forClient($client)->create(['severity' => $severity]);

        return IncidentCase::factory()->forIncident($incident)->create($attributes + [
            'opened_at' => now()->subHour(),
            'ack_due_at' => now()->addHour(),
            'resolve_due_at' => now()->addDay(),
        ]);
    }
}
