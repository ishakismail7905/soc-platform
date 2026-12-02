<?php

namespace Tests\Feature\Correlation;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\IncidentStatus;
use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Incident;
use App\Models\WhitelistEntry;
use App\Services\CorrelationEngine;
use App\Services\WhitelistService;
use App\Support\AuditEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * FR-6 "Mark false positives" (Table 3.7: SOC Analyst), wireframe 05's queue tabs and
 * wireframe 06's analyst actions and full processing trace (Figure 3.26).
 */
class FalsePositiveTest extends TestCase
{
    private Client $client;

    private Carbon $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->t0 = now()->subHour()->startOfMinute();
    }

    /** Store an alert (whitelist checked before the insert) and correlate it, as AlertIngestor does. */
    private function arrive(array $attributes = [], ?Client $client = null): Alert
    {
        static $n = 0;
        $n++;

        $alert = Alert::factory()->make(array_merge([
            'client_id' => ($client ?? $this->client)->id,
            'event_type' => 'port_scan',
            'asset' => 'edge-fw-'.$n,
            'source_tool' => 'Firewall-01',
            'severity' => 'low',
            'source_ip' => '203.0.113.45',
            'destination_ip' => null,
            'username' => null,
            'detected_at' => $this->t0,
            'received_at' => $this->t0,
        ], $attributes));
        if ($entry = app(WhitelistService::class)->match($alert)) {
            $alert->forceFill(['status' => 'suppressed', 'whitelist_entry_id' => $entry->id]);
        }
        $alert->save();
        app(CorrelationEngine::class)->process($alert);

        return $alert->fresh();
    }

    private function falsePositive(Alert $alert, string $reason = 'Approved penetration test from this IP')
    {
        return $this->post(route('alerts.false-positive', $alert->id), ['reason' => $reason]);
    }

    private function logs(): Collection
    {
        return ActivityLog::where('event', AuditEvent::ALERT_FALSE_POSITIVE)->get();
    }

    public function test_analyst_marks_a_false_positive_with_a_reason(): void
    {
        $analyst = $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        $a1 = $this->arrive();
        $a2 = $this->arrive(['detected_at' => $this->t0->copy()->addMinute()]);
        $a3 = $this->arrive(['detected_at' => $this->t0->copy()->addMinutes(2)]);
        $incident = $a1->fresh()->incident;
        $this->assertNotNull($incident);
        $this->assertSame(3, $incident->alerts()->count());

        // No reason, or one that is too short: refused, nothing changes, nothing is logged.
        $this->falsePositive($a2, '')->assertSessionHasErrors('reason');
        $this->falsePositive($a2, ' ab ')->assertSessionHasErrors('reason');
        $this->assertSame('linked', $a2->fresh()->status);
        $this->assertCount(0, $this->logs());

        $this->falsePositive($a2)->assertRedirect(route('alerts.show', $a2->id))->assertSessionHasNoErrors();

        $a2->refresh();
        $this->assertSame('false_positive', $a2->status);
        $this->assertNull($a2->incident_id);
        $this->assertSame('Approved penetration test from this IP', $a2->triage_reason);
        $this->assertSame($analyst->id, $a2->triaged_by);
        $this->assertNotNull($a2->triaged_at);

        // The rest of the incident stays open with its two remaining alerts.
        $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);
        $this->assertSame(2, $incident->alerts()->where('status', 'linked')->count());

        $log = $this->logs()->sole();
        $this->assertSame($analyst->id, $log->user_id);
        $this->assertSame($this->client->id, $log->client_id);
        $this->assertSame($a2->id, (int) $log->subject_id);
        $this->assertSame('Approved penetration test from this IP', $log->properties['reason']);
        $this->assertSame($incident->reference(), $log->properties['incident']);
        $this->assertSame($incident->incidentCase->reference(), $log->properties['case']);

        // Twice, or on a suppressed alert: refused with a message, not logged again.
        $this->falsePositive($a2)->assertSessionHasErrors('alert');
        $entry = WhitelistEntry::factory()->create(['cidr' => '198.51.100.7/32', 'client_id' => $this->client->id]);
        $suppressed = $this->arrive(['source_ip' => '198.51.100.7']);
        $this->assertSame('suppressed', $suppressed->status);
        $this->assertSame($entry->id, $suppressed->whitelist_entry_id);
        $this->falsePositive($suppressed)->assertSessionHasErrors('alert');
        $this->assertSame('suppressed', $suppressed->fresh()->status);
        $this->assertCount(1, $this->logs());

        // An alert that matched no rule (still New) can be marked too.
        $lonely = $this->arrive(['source_ip' => '192.0.2.99', 'event_type' => 'other']);
        $this->assertSame('new', $lonely->status);
        $this->falsePositive($lonely)->assertSessionHasNoErrors();
        $this->assertSame('false_positive', $lonely->fresh()->status);
        $this->assertCount(2, $this->logs());
        $this->assertSame($a3->incident_id, $incident->id);
    }

    public function test_false_positive_on_another_clients_alert_is_403(): void
    {
        $other = Client::factory()->create(['code' => 'CLB']);
        $theirs = $this->arrive([], $other);
        $this->actingAsRole(Role::SocAnalyst, [$this->client]);

        $this->falsePositive($theirs)->assertForbidden();
        $this->post('/alerts/abc/false-positive', ['reason' => 'Approved penetration test'])->assertForbidden();
        $this->post('/alerts/999999/false-positive', ['reason' => 'Approved penetration test'])->assertForbidden();

        $this->assertSame('new', $theirs->fresh()->status);
        $this->assertCount(0, $this->logs());
    }

    public function test_last_alert_false_positive_dismisses_incident_and_case(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        $a1 = $this->arrive();
        $a2 = $this->arrive(['detected_at' => $this->t0->copy()->addMinute()]);
        $incident = $a2->incident;
        $case = $incident->incidentCase;

        $this->falsePositive($a1)->assertSessionHasNoErrors();
        $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);

        $this->falsePositive($a2)->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'dismissed'));
        $this->assertSame(IncidentStatus::Dismissed, $incident->fresh()->status);
        $this->assertSame(CaseStatus::Dismissed, $case->fresh()->status);
        $this->assertTrue($this->logs()->last()->properties['dismissed']);
    }

    public function test_severity_recalculated_after_false_positive(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        $low = $this->arrive();
        $high = $this->arrive(['severity' => 'high', 'detected_at' => $this->t0->copy()->addMinute()]);
        $incident = $high->incident;
        $this->assertSame(AlertSeverity::High, $incident->severity);

        $this->falsePositive($high)->assertSessionHasNoErrors();
        $this->assertSame(AlertSeverity::Low, $incident->fresh()->severity);
        $this->assertSame(AlertSeverity::Low, $incident->incidentCase->fresh()->severity);
        $log = $this->logs()->sole();
        $this->assertSame(['from' => 'high', 'to' => 'low'], $log->properties['severity']);
        $this->assertSame($incident->id, $low->fresh()->incident_id);

        // R2 floor (FR-5): the escalation stays while the successful login is in the incident.
        $failure = ['event_type' => 'auth_failure', 'username' => 'staff01', 'asset' => 'vpn-gw-01', 'source_ip' => '203.0.113.66'];
        $failures = collect(range(0, 4))->map(fn ($i) => $this->arrive($failure + ['detected_at' => $this->t0->copy()->addMinutes(20 + $i)]));
        $this->arrive(['event_type' => 'auth_success', 'username' => 'staff01', 'asset' => 'vpn-gw-01',
            'source_ip' => '203.0.113.66', 'detected_at' => $this->t0->copy()->addMinutes(25)]);
        $bruteForce = $failures->first()->fresh()->incident;
        $this->assertSame(AlertSeverity::High, $bruteForce->severity);

        $this->falsePositive($failures->first())->assertSessionHasNoErrors();
        $this->assertSame(AlertSeverity::High, $bruteForce->fresh()->severity);
    }

    public function test_auditor_and_viewer_cannot_triage(): void
    {
        $alert = $this->arrive();

        foreach ([Role::Auditor, Role::ClientViewer] as $role) {
            $this->actingAsRole($role, [$this->client]);
            $this->falsePositive($alert)->assertForbidden();
        }
        $this->assertSame('new', $alert->fresh()->status);
        $this->assertCount(0, $this->logs());

        foreach ([Role::SuperAdmin, Role::ItManager, Role::SocAnalyst] as $role) {
            $this->actingAsRole($role, [$this->client]);
            $this->get(route('alerts.show', $alert->id))->assertOk()
                ->assertSee('Analyst actions')
                ->assertSee('Mark false positive')
                ->assertSee('Every action is written to the audit trail.');
        }
    }

    public function test_trace_shows_rule_and_incident(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        $failure = ['event_type' => 'auth_failure', 'username' => 'j.tan', 'asset' => 'vpn-gw-01', 'source_ip' => '203.0.113.45'];
        foreach (range(0, 4) as $i) {
            $this->arrive($failure + ['detected_at' => $this->t0->copy()->addMinutes($i)]);
        }
        $success = $this->arrive(['event_type' => 'auth_success', 'username' => 'j.tan', 'asset' => 'vpn-gw-01',
            'source_ip' => '203.0.113.45', 'detected_at' => $this->t0->copy()->addMinutes(5)]);
        $incident = $success->incident;

        $this->get(route('alerts.show', $success->id))->assertOk()
            ->assertSeeInOrder([
                'Source IP on whitelist?', 'No',
                'Critical alert, or malware on a server?', 'No',
                'any rule matched?', 'R2',
                'R2 brute force followed by success from same IP?', 'Yes → raised to at least High',
                'Matching open incident exists?', 'Yes → '.$incident->reference(),
                'Attached to '.$incident->incidentCase->reference(), 'Linked',
            ])
            ->assertSee('Open '.$incident->incidentCase->reference())
            ->assertDontSee('added to this trace in Sprints 3 and 4');

        // The first failure opened the incident; its trace says so.
        $first = Alert::where('event_type', 'auth_failure')->orderBy('id')->first();
        $this->get(route('alerts.show', $first->id))->assertOk()
            ->assertSeeInOrder(['Matching open incident exists?', 'No → opened '.$incident->reference()]);

        // Whitelisted: the trace stops at the whitelist.
        WhitelistEntry::factory()->create(['cidr' => '198.51.100.0/24', 'label' => 'Pen test vendor', 'client_id' => null]);
        $suppressed = $this->arrive(['source_ip' => '198.51.100.9']);
        $this->get(route('alerts.show', $suppressed->id))->assertOk()
            ->assertSeeInOrder(['Source IP on whitelist?', 'Yes → 198.51.100.0/24 (Pen test vendor)', 'Suppressed'])
            ->assertDontSee('Matching open incident exists?')
            ->assertDontSee('Mark false positive</button>', false);

        // No rule: stays New.
        $new = $this->arrive(['source_ip' => '192.0.2.50']);
        $this->get(route('alerts.show', $new->id))->assertOk()
            ->assertSeeInOrder(['any rule matched?', 'None → stays New in the triage queue']);

        // After a false positive the trace names who marked it and the reason is shown.
        $this->falsePositive($new, 'Known scanner run by the client')->assertSessionHasNoErrors();
        $this->get(route('alerts.show', $new->id))->assertOk()
            ->assertSee('Known scanner run by the client')
            ->assertSee('ALERT_FALSE_POSITIVE');
    }

    public function test_suppressed_and_false_positive_tabs(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        WhitelistEntry::factory()->create(['cidr' => '198.51.100.0/24', 'client_id' => $this->client->id]);
        $suppressed = $this->arrive(['source_ip' => '198.51.100.9']);
        $fp = $this->arrive(['source_ip' => '192.0.2.10']);
        $this->falsePositive($fp)->assertSessionHasNoErrors();
        $new = $this->arrive(['source_ip' => '192.0.2.11']);

        $this->get(route('alerts.index'))->assertOk()
            ->assertSee('All alerts (3)')
            ->assertSee('Triage queue · New (1)')
            ->assertSee('Suppressed (1)')
            ->assertSee('False positives (1)');

        $this->get(route('alerts.index', ['tab' => 'suppressed']))->assertOk()
            ->assertSee($suppressed->reference())->assertDontSee($fp->reference())->assertDontSee($new->reference());

        $this->get(route('alerts.index', ['tab' => 'false_positive']))->assertOk()
            ->assertSee($fp->reference())->assertDontSee($suppressed->reference())->assertDontSee($new->reference());

        $this->get(route('alerts.index', ['tab' => 'bogus']))->assertRedirect(route('alerts.index'));
    }
}
