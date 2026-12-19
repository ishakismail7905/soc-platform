<?php

namespace Tests\Feature\Alerts;

use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Support\AuditEvent;
use Tests\TestCase;

/**
 * Table 3.7 "View Alerts and Incidents: analysts see only their clients" (FR-2, FR-14).
 * Wireframes 05 (Alert Queue) and 06 (Alert Detail).
 */
class AlertQueueTest extends TestCase
{
    private Client $clientA;

    private Client $clientB;

    private Alert $alertA;

    private Alert $alertB;

    private Alert $internal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clientA = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->clientB = Client::factory()->create(['code' => 'CLB', 'name' => 'Client B']);
        $source = AlertSource::factory()->create(['client_id' => $this->clientA->id, 'name' => 'VPN-GW', 'key_prefix' => 'abcd1234']);

        $this->alertA = Alert::factory()->fromSource($source)->create([
            'asset' => 'vpn-gw-01', 'source_ip' => '203.0.113.45', 'destination_ip' => '192.0.2.5', 'destination_port' => 443,
            'title' => 'Successful login after repeated failures', 'severity_reported' => 'Warning',
            'detected_at_reported' => '2026-11-08T06:29:57Z',
        ]);
        $this->alertB = Alert::factory()->forClient($this->clientB)->create(['asset' => 'app-srv-03', 'source_ip' => '198.51.100.99']);
        $this->internal = Alert::factory()->internal()->create(['asset' => 'SOC platform', 'title' => 'Account locked after repeated failed sign-ins']);
    }

    public function test_queue_shows_only_visible_alerts(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);

        $this->get(route('alerts.index'))->assertOk()
            ->assertSee($this->alertA->reference())
            ->assertSee('Client A · vpn-gw-01')
            ->assertSee('203.0.113.45 → 192.0.2.5:443')
            ->assertDontSee($this->alertB->reference())
            ->assertDontSee($this->internal->reference());
    }

    public function test_all_client_roles_see_internal_alerts_as_internal(): void
    {
        $this->actingAsRole(Role::ItManager);

        $this->get(route('alerts.index'))->assertOk()
            ->assertSee($this->alertB->reference())
            ->assertSee($this->internal->reference())
            ->assertSee('Internal · SOC platform');
    }

    public function test_client_viewer_and_auditor_cannot_open_the_queue(): void
    {
        $this->actingAsRole(Role::ClientViewer, [$this->clientA]);
        $this->get(route('alerts.index'))->assertForbidden();
        $this->get(route('alerts.show', $this->alertA->id))->assertForbidden();

        $this->actingAsRole(Role::Auditor);
        $this->get(route('alerts.index'))->assertForbidden();
    }

    public function test_foreign_and_missing_alerts_give_identical_403(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);

        $foreign = $this->get(route('alerts.show', $this->alertB->id))->assertForbidden()->getContent();
        $missing = $this->get(route('alerts.show', 999999))->assertForbidden()->getContent();

        $this->assertSame($foreign, $missing);
        $this->assertSame(2, ActivityLog::where('event', AuditEvent::ACCESS_DENIED)->count());
    }

    public function test_non_numeric_alert_id_gives_403(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);

        $this->get('/alerts/1abc')->assertForbidden();
    }

    public function test_client_filter_cannot_reach_a_foreign_client(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);

        $this->get(route('alerts.index', ['client_id' => $this->clientB->id]))->assertSessionHasErrors('client_id');
    }

    public function test_filters_and_tabs(): void
    {
        $this->actingAsRole(Role::ItManager);
        $this->alertB->forceFill(['status' => 'suppressed'])->save();

        $this->get(route('alerts.index', ['client_id' => $this->clientB->id]))->assertOk()
            ->assertSee($this->alertB->reference())->assertDontSee($this->alertA->reference());

        $this->get(route('alerts.index', ['tab' => 'new']))->assertOk()
            ->assertSee($this->alertA->reference())->assertDontSee($this->alertB->reference())
            ->assertSee('Triage queue · New (2)');

        $this->get(route('alerts.index', ['severity' => 'critical']))->assertOk()->assertDontSee($this->alertA->reference());
        $this->get(route('alerts.index', ['source_tool' => 'VPN-GW']))->assertOk()
            ->assertSee($this->alertA->reference())->assertDontSee($this->alertB->reference());
        $this->get(route('alerts.index', ['severity' => 'urgent']))->assertSessionHasErrors('severity');
    }

    public function test_period_filter_uses_received_time(): void
    {
        $this->actingAsRole(Role::ItManager);
        $old = Alert::factory()->forClient($this->clientA)->create(['received_at' => now()->subDays(3)]);

        $this->get(route('alerts.index'))->assertDontSee($old->reference()); // last 24 h by default
        $this->get(route('alerts.index', ['period' => '7d']))->assertSee($old->reference());
    }

    public function test_new_tab_lists_old_new_alerts_unless_a_period_is_chosen(): void
    {
        $this->actingAsRole(Role::ItManager);
        $old = Alert::factory()->forClient($this->clientA)->create(['status' => 'new', 'received_at' => now()->subDays(3)]);

        $this->get(route('alerts.index', ['tab' => 'new']))->assertSee($old->reference())
            ->assertSee('New ('.Alert::where('status', 'new')->count().')');
        $this->get(route('alerts.index', ['tab' => 'new', 'period' => '24h']))->assertDontSee($old->reference());
        $recent = Alert::where('received_at', '>=', now()->subDay())->count();
        $this->get(route('alerts.index', ['tab' => 'new']))->assertSee('value="all" selected', false)
            ->assertSee("All alerts ({$recent})"); // what that tab lists when opened
    }

    public function test_search_finds_by_ip_asset_and_reference_within_scope(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);

        $this->get(route('alerts.index', ['q' => '203.0.113.45']))->assertSee($this->alertA->reference());
        $this->get(route('alerts.index', ['q' => 'vpn-gw']))->assertSee($this->alertA->reference());
        $this->get(route('alerts.index', ['q' => $this->alertA->reference()]))->assertSee($this->alertA->reference());

        // Another client's IP and alert ID find nothing for this analyst.
        $this->get(route('alerts.index', ['q' => '198.51.100.99']))->assertDontSee($this->alertB->reference());
        $this->get(route('alerts.index', ['q' => $this->alertB->reference()]))->assertDontSee('ALR-'.$this->alertB->id.'<');

        // LIKE wildcards are matched literally, not as "anything".
        $this->get(route('alerts.index', ['q' => '%']))->assertDontSee($this->alertA->reference());
    }

    public function test_alert_text_is_escaped_on_queue_and_detail(): void
    {
        $this->actingAsRole(Role::ItManager);
        $evil = Alert::factory()->forClient($this->clientA)->create([
            'title' => '<script>alert(1)</script>', 'asset' => '=HYPERLINK("http://x")', 'raw_payload' => '<img src=x onerror=alert(2)>',
        ]);

        $this->get(route('alerts.index'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('=HYPERLINK(&quot;http://x&quot;)', false);

        $this->get(route('alerts.show', $evil->id))->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<img src=x', false)
            ->assertSee('&lt;img src=x onerror=alert(2)&gt;', false);
    }

    public function test_detail_shows_raw_log_hash_and_reported_values(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);

        $this->get(route('alerts.show', $this->alertA->id))->assertOk()
            ->assertSee($this->alertA->reference().' · Successful login after repeated failures')
            ->assertSee('Raw log (stored unchanged, read-only)')
            ->assertSee($this->alertA->raw_hash)
            ->assertSee('2026-11-08T06:29:57Z')
            ->assertSee('Warning')
            ->assertSee('VPN-GW (API key anx_abcd1234)')
            ->assertSee('Processing trace')
            ->assertSee('API key valid and within rate limit?');
    }

    public function test_upload_button_only_for_uploaders(): void
    {
        $this->actingAsRole(Role::ItManager);
        $this->get(route('alerts.index'))->assertSee('Upload CSV / JSON');

        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);
        $this->get(route('alerts.index'))->assertDontSee('Upload CSV / JSON');
    }

    public function test_sidebar_alert_queue_item_is_enabled(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);

        $this->get(route('dashboard'))->assertSee('href="'.route('alerts.index').'"', false);
    }

    public function test_a_refused_filter_returns_to_the_queue_with_the_message(): void
    {
        // Found in manual test TC-20: "back" pointed at the previous page (there, a 403 page).
        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);

        $this->from('/alerts/999999')->get(route('alerts.index', ['client_id' => $this->clientB->id]))
            ->assertRedirect(route('alerts.index'))
            ->assertSessionHasErrors(['client_id' => 'Choose one of your clients.']);
    }
}
