<?php

namespace Tests\Feature\Correlation;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\IncidentStatus;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Support\AuditEvent;
use App\Support\CaseTimeline;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * FR-6 "merge or split incidents" (Table 3.7: SOC Analyst), wireframe 07: "Moving alerts
 * recalculates incident severity as the highest remaining alert and is written to the audit trail."
 */
class MergeSplitTest extends TestCase
{
    private Client $client;

    private const REASON = 'Same attacker campaign across the web tier';

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['code' => 'CLC', 'name' => 'Client C']);
    }

    /**
     * An open incident with its case and one linked alert per severity given.
     *
     * @param  list<string>  $severities
     * @return array{0: Incident, 1: Collection<int, Alert>}
     */
    private function incident(array $severities, ?Client $client = null, RuleCode $rule = RuleCode::R1, string $title = 'Same source IP 198.51.100.7'): array
    {
        $client ??= $this->client;
        $order = AlertSeverity::cases();
        $highest = collect($severities)->map(fn ($s) => AlertSeverity::from($s))
            ->sortBy(fn ($s) => array_search($s, $order, true))->last();

        $incident = Incident::factory()->forClient($client)->create(['rule' => $rule, 'title' => $title, 'severity' => $highest]);
        IncidentCase::factory()->forIncident($incident)->create();

        $alerts = collect($severities)->map(fn ($s, $i) => Alert::factory()->forClient($client)->create([
            'severity' => $s,
            'status' => 'linked',
            'incident_id' => $incident->id,
            'correlation_rule' => $rule,
            'source_ip' => '198.51.100.7',
            'detected_at' => now()->subMinutes(30 - $i),
        ]));

        return [$incident, $alerts];
    }

    private function logs(string $event): Collection
    {
        return ActivityLog::where('event', $event)->get();
    }

    private function changeLogs(): int
    {
        return ActivityLog::whereIn('event', [AuditEvent::INCIDENT_SPLIT, AuditEvent::ALERTS_MOVED, AuditEvent::INCIDENT_MERGED])->count();
    }

    public function test_split_creates_new_incident_and_case(): void
    {
        $analyst = $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        [$source, $alerts] = $this->incident(['low', 'medium', 'high']);

        $this->get(route('incidents.show', $source->id))->assertOk()
            ->assertSee($source->reference().' · Same source IP 198.51.100.7 (rule R1) · Client C')
            ->assertSee('Moving alerts recalculates incident severity as the highest remaining alert and is written to the audit trail.')
            ->assertSee('Split selected into new incident')
            ->assertSee($alerts[2]->reference());

        // Splitting every alert out would only rename the incident: refused, nothing changes.
        $this->post(route('incidents.split', $source->id), ['alerts' => $alerts->pluck('id')->all(), 'reason' => self::REASON])
            ->assertSessionHasErrors('alerts');
        $this->assertSame(1, Incident::count());

        $this->post(route('incidents.split', $source->id), ['alerts' => [$alerts[2]->id], 'reason' => self::REASON])
            ->assertSessionHasNoErrors()->assertRedirect();

        $new = Incident::whereKeyNot($source->id)->sole();
        $this->assertSame($this->client->id, $new->client_id);
        $this->assertSame(RuleCode::R1, $new->rule);
        $this->assertSame(IncidentStatus::Open, $new->status);
        $this->assertSame(AlertSeverity::High, $new->severity);
        $this->assertSame(CaseStatus::Open, $new->incidentCase->status);
        $this->assertSame(AlertSeverity::High, $new->incidentCase->severity);
        $this->assertSame($new->id, $alerts[2]->fresh()->incident_id);
        $this->assertSame('linked', $alerts[2]->fresh()->status);

        // Source keeps the highest remaining alert, and so does its case.
        $this->assertSame(AlertSeverity::Medium, $source->fresh()->severity);
        $this->assertSame(AlertSeverity::Medium, $source->incidentCase->fresh()->severity);
        $this->assertSame(IncidentStatus::Open, $source->fresh()->status);
        $this->assertSame(2, $source->alerts()->count());

        $log = $this->logs(AuditEvent::INCIDENT_SPLIT)->sole();
        $this->assertSame($analyst->id, $log->user_id);
        $this->assertSame($this->client->id, $log->client_id);
        $this->assertSame([$alerts[2]->id], $log->properties['alerts']);
        $this->assertSame(['from' => $source->reference(), 'to' => $new->reference()], $log->properties['incident']);
        $this->assertSame(['from' => $source->incidentCase->reference(), 'to' => $new->incidentCase->reference()], $log->properties['case']);
        $this->assertSame(['from' => 'high', 'to' => 'medium'], $log->properties['source_severity']);
        $this->assertSame(self::REASON, $log->properties['reason']);

        // The reason is logged on the incident, and the case's audit trail shows it too.
        $this->assertContains($log->id, CaseTimeline::auditTrail($source->incidentCase)->pluck('id')->all());
        $this->assertContains($log->id, CaseTimeline::auditTrail($new->incidentCase)->pluck('id')->all()); // the receiving side too
    }

    public function test_move_recalculates_both_severities(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        [$source, $alerts] = $this->incident(['low', 'high']);
        [$target, $targetAlerts] = $this->incident(['medium'], rule: RuleCode::R4, title: 'Same event type spread');

        $this->get(route('incidents.show', ['id' => $source->id, 'target' => $target->id]))->assertOk()
            ->assertSee($target->reference().' · '.$target->incidentCase->reference().' · Same event type spread (R4)')
            ->assertSee('High (highest alert across both groups)')
            ->assertSee('Alerts attach to '.$target->incidentCase->reference().'; no duplicate case');

        $this->post(route('incidents.move', $source->id), ['alerts' => [$alerts[1]->id], 'target_id' => $target->id, 'reason' => self::REASON])
            ->assertSessionHasNoErrors();

        $this->assertSame($target->id, $alerts[1]->fresh()->incident_id);
        $this->assertSame(AlertSeverity::High, $target->fresh()->severity);
        $this->assertSame(AlertSeverity::High, $target->incidentCase->fresh()->severity);
        $this->assertSame(AlertSeverity::Low, $source->fresh()->severity);
        $this->assertSame(AlertSeverity::Low, $source->incidentCase->fresh()->severity);
        $this->assertSame(IncidentStatus::Open, $source->fresh()->status);

        $log = $this->logs(AuditEvent::ALERTS_MOVED)->sole();
        $this->assertSame([$alerts[1]->id], $log->properties['alerts']);
        $this->assertSame(['from' => $source->reference(), 'to' => $target->reference()], $log->properties['incident']);
        $this->assertSame(['from' => 'high', 'to' => 'low'], $log->properties['source_severity']);
        $this->assertSame(['from' => 'medium', 'to' => 'high'], $log->properties['target_severity']);

        // Moving the last alert out leaves nothing behind: the source is merged into the target.
        $this->post(route('incidents.move', $source->id), ['alerts' => [$alerts[0]->id], 'target_id' => $target->id, 'reason' => self::REASON])
            ->assertSessionHasNoErrors();
        $this->assertSame(IncidentStatus::Merged, $source->fresh()->status);
        $this->assertSame($target->id, $source->fresh()->merged_into_id);
        $this->assertSame(CaseStatus::Merged, $source->incidentCase->fresh()->status);
        $this->assertSame(3, $target->alerts()->count());
        $this->assertTrue($this->logs(AuditEvent::ALERTS_MOVED)->last()->properties['source_merged']);
    }

    public function test_merge_closes_source_as_merged_no_duplicate_case(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        [$source, $alerts] = $this->incident(['medium', 'medium']);
        [$target] = $this->incident(['low'], rule: RuleCode::R4, title: 'Same event type spread');

        $this->post(route('incidents.merge', $source->id), ['target_id' => $target->id, 'reason' => self::REASON])
            ->assertSessionHasNoErrors()->assertRedirect(route('incidents.show', $target->id));

        $source->refresh();
        $this->assertSame(IncidentStatus::Merged, $source->status);
        $this->assertSame($target->id, $source->merged_into_id);
        $this->assertSame(CaseStatus::Merged, $source->incidentCase->status);
        $this->assertSame(0, $source->alerts()->count());
        $this->assertSame(3, $target->alerts()->where('status', 'linked')->count());
        $this->assertSame(AlertSeverity::Medium, $target->fresh()->severity);
        $this->assertSame(AlertSeverity::Medium, $target->incidentCase->fresh()->severity);
        $this->assertSame(RuleCode::R4, $target->fresh()->rule);

        // No duplicate case: one open case left for the client, and no new incident or case was made.
        $this->assertSame(1, IncidentCase::where('client_id', $this->client->id)->where('status', 'open')->count());
        $this->assertSame(2, IncidentCase::count());

        $log = $this->logs(AuditEvent::INCIDENT_MERGED)->sole();
        $this->assertSame($alerts->pluck('id')->sort()->values()->all(), $log->properties['alerts']);
        $this->assertSame(['from' => $source->reference(), 'to' => $target->reference()], $log->properties['incident']);
        $this->assertSame(['from' => 'low', 'to' => 'medium'], $log->properties['target_severity']);

        // The merged incident says where it went, and cannot be merged again.
        $this->get(route('incidents.show', $source->id))->assertOk()->assertSeeText('Merged into '.$target->reference());
        [$third] = $this->incident(['low']);
        $this->post(route('incidents.merge', $source->id), ['target_id' => $third->id, 'reason' => self::REASON])
            ->assertSessionHasErrors('incident');
        $this->assertSame(1, $this->changeLogs());
    }

    public function test_merge_target_must_be_an_open_incident_of_the_same_client(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        [$source, $alerts] = $this->incident(['low', 'medium']);
        $other = Client::factory()->create(['code' => 'CLB']);
        [$theirs] = $this->incident(['low'], $other);
        [$merged] = $this->incident(['low']);
        $merged->forceFill(['status' => IncidentStatus::Merged])->save();
        [$dismissed] = $this->incident(['low']);
        $dismissed->forceFill(['status' => IncidentStatus::Dismissed])->save();

        $bodies = [];
        foreach ([$theirs->id, $merged->id, $dismissed->id, $source->id, 999999, 'abc'] as $target) {
            foreach (['incidents.merge', 'incidents.move'] as $route) {
                $response = $this->post(route($route, $source->id), ['alerts' => [$alerts[0]->id], 'target_id' => $target, 'reason' => self::REASON]);
                $response->assertForbidden();
                $bodies[] = $response->getContent();
            }
        }
        $this->assertCount(1, array_unique($bodies));

        // Another client's incident as the source: the same 403, on the page and on every action.
        $this->get(route('incidents.show', $theirs->id))->assertForbidden();
        $this->get('/incidents/abc')->assertForbidden();
        $this->post(route('incidents.split', $theirs->id), ['alerts' => [$alerts[0]->id], 'reason' => self::REASON])->assertForbidden();
        $this->post(route('incidents.merge', $theirs->id), ['target_id' => $source->id, 'reason' => self::REASON])->assertForbidden();

        // Their incident is not offered as a target either.
        $this->get(route('incidents.show', $source->id))->assertOk()
            ->assertDontSee($theirs->reference().' · ')->assertDontSee($merged->reference().' · ');

        $this->assertSame(IncidentStatus::Open, $source->fresh()->status);
        $this->assertSame(2, $source->alerts()->count());
        $this->assertSame(0, $this->changeLogs());
    }

    public function test_selected_alerts_must_belong_to_this_incident(): void
    {
        $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        [$source, $alerts] = $this->incident(['low', 'medium', 'high']);
        [$target, $targetAlerts] = $this->incident(['low']);
        $other = Client::factory()->create(['code' => 'CLB']);
        [, $theirAlerts] = $this->incident(['low'], $other);

        foreach ([[$targetAlerts[0]->id], [$alerts[0]->id, $theirAlerts[0]->id], [999999], [], ['x']] as $selection) {
            $this->post(route('incidents.split', $source->id), ['alerts' => $selection, 'reason' => self::REASON])
                ->assertSessionHasErrors('alerts');
            $this->post(route('incidents.move', $source->id), ['alerts' => $selection, 'target_id' => $target->id, 'reason' => self::REASON])
                ->assertSessionHasErrors('alerts');
        }

        // Move and merge need a target.
        $this->post(route('incidents.move', $source->id), ['alerts' => [$alerts[0]->id], 'reason' => self::REASON])
            ->assertSessionHasErrors('target_id');
        $this->post(route('incidents.merge', $source->id), ['reason' => self::REASON])->assertSessionHasErrors('target_id');

        $this->assertSame(3, $source->alerts()->count());
        $this->assertSame($other->id, $theirAlerts[0]->fresh()->client_id);
        $this->assertSame(1, $target->alerts()->count());
        $this->assertSame(3, Incident::count());
        $this->assertSame(0, $this->changeLogs());
    }

    public function test_reason_required_and_logged(): void
    {
        [$source, $alerts] = $this->incident(['low', 'medium']);
        [$target] = $this->incident(['low']);

        // Auditor and client viewer: no alerts.view and no alerts.triage, so neither the page nor any change.
        foreach ([Role::Auditor, Role::ClientViewer] as $role) {
            $this->actingAsRole($role, [$this->client]);
            $this->post(route('incidents.split', $source->id), ['alerts' => [$alerts[0]->id], 'reason' => self::REASON])->assertForbidden();
            $this->post(route('incidents.move', $source->id), ['alerts' => [$alerts[0]->id], 'target_id' => $target->id, 'reason' => self::REASON])->assertForbidden();
            $this->post(route('incidents.merge', $source->id), ['target_id' => $target->id, 'reason' => self::REASON])->assertForbidden();
            $this->get(route('incidents.show', $source->id))->assertForbidden();
        }

        $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        foreach (['', ' abc ', str_repeat('x', 501)] as $reason) {
            $this->post(route('incidents.split', $source->id), ['alerts' => [$alerts[0]->id], 'reason' => $reason])->assertSessionHasErrors('reason');
            $this->post(route('incidents.move', $source->id), ['alerts' => [$alerts[0]->id], 'target_id' => $target->id, 'reason' => $reason])->assertSessionHasErrors('reason');
            $this->post(route('incidents.merge', $source->id), ['target_id' => $target->id, 'reason' => $reason])->assertSessionHasErrors('reason');
        }
        $this->assertSame(2, $source->alerts()->count());
        $this->assertSame(0, $this->changeLogs());

        $this->post(route('incidents.merge', $source->id), ['target_id' => $target->id, 'reason' => '  '.self::REASON.'  '])->assertSessionHasNoErrors();
        $log = $this->logs(AuditEvent::INCIDENT_MERGED)->sole();
        $this->assertSame(self::REASON, $log->properties['reason']);
        $this->assertSame($this->client->id, $log->client_id);

        // The alert detail's "Move to another incident" link and incident reference now open this page.
        $this->get(route('alerts.show', $alerts[0]->id))->assertOk()
            ->assertSee(route('incidents.show', $target->id), false)
            ->assertSee('Move to another incident</a>', false);
    }
}
