<?php

namespace Tests\Feature\Cases;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Enums\TargetUnit;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\ResponseTarget;
use App\Models\User;
use App\Services\IncidentService;
use App\Support\AuditEvent;
use App\Support\CaseTargetCell;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Incident Cases / My Cases (wireframe 10): the list, its filters, the response-target cell (FR-9)
 * and IT Manager assignment (FR-8, Table 3.2 "Assign and reassign cases").
 */
class CaseListTest extends TestCase
{
    private Client $clientA;

    private Client $clientB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clientA = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->clientB = Client::factory()->create(['code' => 'CLB', 'name' => 'Client B']);
    }

    public function test_list_scoped_to_visible_clients(): void
    {
        $a = $this->makeCase($this->clientA, 'Brute force then successful login - VPN');
        $b = $this->makeCase($this->clientB, 'Same event type on 3 hosts');
        $internal = $this->makeCase(null, 'Account locked after repeated failed sign-ins');

        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);
        $this->get(route('cases.index', ['assigned' => 'all']))->assertOk()
            ->assertSee('My Cases')
            ->assertSee($a->reference())->assertSee('Brute force then successful login - VPN')
            ->assertDontSee($b->reference())
            ->assertDontSee($internal->reference());

        // A client filter cannot reach another client's cases: refused and sent back to the plain list.
        $this->get(route('cases.index', ['client_id' => $this->clientB->id]))
            ->assertRedirect(route('cases.index'))->assertSessionHasErrors('client_id');

        $this->actingAsRole(Role::ItManager);
        $this->get(route('cases.index'))->assertOk()
            ->assertSee('Incident Cases')
            ->assertSee($a->reference())
            ->assertSee($b->reference())
            ->assertSee($internal->reference())
            ->assertSee('Internal');

        $this->get(route('cases.index', ['client_id' => $this->clientB->id]))->assertOk()
            ->assertSee($b->reference())->assertDontSee($a->reference());

        // Search by case ID or by title.
        $this->get(route('cases.index', ['q' => $b->reference()]))->assertOk()
            ->assertSee($b->reference())->assertDontSee($a->reference());
        $this->get(route('cases.index', ['q' => 'successful login']))->assertOk()
            ->assertSee($a->reference())->assertDontSee($b->reference());
    }

    public function test_analyst_default_filter_is_assigned_to_me(): void
    {
        $aiman = $this->analyst('Aiman R.', $this->clientA);
        $farah = $this->analyst('Farah N.', $this->clientA);

        $mine = $this->makeCase($this->clientA, 'Mine', ['assigned_to' => $aiman->id]);
        $hers = $this->makeCase($this->clientA, 'Hers', ['assigned_to' => $farah->id]);
        $nobody = $this->makeCase($this->clientA, 'Nobody yet');
        $closed = $this->makeCase($this->clientA, 'Old one', ['assigned_to' => $aiman->id, 'status' => CaseStatus::Closed]);

        $this->actingAs($aiman);

        // D-1: "Assigned to me" by default, and Open, In Progress and Resolved only.
        $this->get(route('cases.index'))->assertOk()
            ->assertSee($mine->reference())
            ->assertDontSee($hers->reference())
            ->assertDontSee($nobody->reference())
            ->assertDontSee($closed->reference());

        // The rest of their clients' cases are one filter away (Table 3.2).
        $this->get(route('cases.index', ['assigned' => 'all']))->assertOk()
            ->assertSee($mine->reference())->assertSee($hers->reference())->assertSee($nobody->reference());
        $this->get(route('cases.index', ['assigned' => 'unassigned']))->assertOk()
            ->assertSee($nobody->reference())->assertDontSee($mine->reference());
        $this->get(route('cases.index', ['status' => 'closed']))->assertOk()
            ->assertSee($closed->reference())->assertDontSee($mine->reference());

        // Analysts get no assign control.
        $this->get(route('cases.index', ['assigned' => 'all']))->assertDontSee('name="assignee_id"', false);

        // The IT Manager sees every assignment by default.
        $this->actingAsRole(Role::ItManager);
        $this->get(route('cases.index'))->assertOk()
            ->assertSee($mine->reference())->assertSee($hers->reference())->assertSee($nobody->reference());
        $this->get(route('cases.index', ['assigned' => $farah->id]))->assertOk()
            ->assertSee($hers->reference())->assertDontSee($mine->reference());
    }

    public function test_it_manager_assigns_only_analysts_of_that_client(): void
    {
        $aiman = $this->analyst('Aiman R.', $this->clientA);
        $hafiz = $this->analyst('Hafiz M.', $this->clientB);
        $gone = $this->analyst('Former Analyst', $this->clientA);
        $gone->forceFill(['is_active' => false])->save();
        $case = $this->makeCase($this->clientA, 'Brute force');
        $internal = $this->makeCase(null, 'Platform lockout');

        $manager = $this->actingAsRole(Role::ItManager);
        $otherManager = User::factory()->withRole(Role::ItManager)->create(['name' => 'Nadia K.']);

        // The select on the row offers only active analysts of Client A.
        $this->get(route('cases.index'))->assertOk()
            ->assertSee('name="assignee_id"', false)
            ->assertSee('Aiman R.');

        $refused = [
            $hafiz->id,         // analyst of another client
            $gone->id,          // deactivated
            $otherManager->id,  // not a SOC Analyst
            999999,             // no such user
        ];
        foreach ($refused as $id) {
            $this->from(route('cases.index'))->post(route('cases.assign', $case->id), ['assignee_id' => $id])
                ->assertRedirect(route('cases.index'))->assertSessionHasErrors('assignee_id');
        }
        $this->assertNull($case->fresh()->assigned_to);
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::CASE_ASSIGN)->count());

        $this->post(route('cases.assign', $case->id), ['assignee_id' => $aiman->id])
            ->assertRedirect()->assertSessionHas('status');
        $fresh = $case->fresh();
        $this->assertSame($aiman->id, $fresh->assigned_to);
        $this->assertSame($manager->id, $fresh->assigned_by);
        $this->assertNotNull($fresh->assigned_at);
        $this->assertSame(CaseStatus::Open, $fresh->status); // acknowledging is the analyst's step

        // Internal platform cases are hidden from analysts, so only an IT Manager can take them.
        $this->post(route('cases.assign', $internal->id), ['assignee_id' => $aiman->id])->assertSessionHasErrors('assignee_id');
        $this->post(route('cases.assign', $internal->id), ['assignee_id' => $otherManager->id])->assertSessionHas('status');
        $this->assertSame($otherManager->id, $internal->fresh()->assigned_to);

        // A closed case cannot be reassigned from the list.
        $closed = $this->makeCase($this->clientA, 'Closed', ['status' => CaseStatus::Closed]);
        $this->post(route('cases.assign', $closed->id), ['assignee_id' => $aiman->id])->assertSessionHasErrors('assignee_id');
        $this->assertNull($closed->fresh()->assigned_to);

        // Bad ids are the same 403.
        $this->post(route('cases.assign', 'abc'), ['assignee_id' => $aiman->id])->assertForbidden();
        $this->post(route('cases.assign', 999999), ['assignee_id' => $aiman->id])->assertForbidden();

        // Analysts and the Auditor cannot assign, even a case of their own client.
        $this->actingAs($aiman);
        $this->post(route('cases.assign', $case->id), ['assignee_id' => $aiman->id])->assertForbidden();
        $this->actingAsRole(Role::Auditor);
        $this->post(route('cases.assign', $case->id), ['assignee_id' => $aiman->id])->assertForbidden();
    }

    public function test_assignment_logged_from_to(): void
    {
        $aiman = $this->analyst('Aiman R.', $this->clientA);
        $farah = $this->analyst('Farah N.', $this->clientA);
        $case = $this->makeCase($this->clientA, 'Brute force');
        $manager = $this->actingAsRole(Role::ItManager);

        $this->post(route('cases.assign', $case->id), ['assignee_id' => $aiman->id])->assertSessionHas('status');
        $this->post(route('cases.assign', $case->id), ['assignee_id' => $farah->id])->assertSessionHas('status');
        // Choosing the current assignee again changes and logs nothing.
        $this->post(route('cases.assign', $case->id), ['assignee_id' => $farah->id])->assertSessionHasErrors('assignee_id');

        $logs = ActivityLog::where('event', AuditEvent::CASE_ASSIGN)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertSame($manager->id, $log->user_id);
            $this->assertSame($case->id, $log->subject_id);
            $this->assertSame($this->clientA->id, $log->client_id);
            $this->assertSame($case->reference(), $log->properties['case']);
        }
        $this->assertSame(['from' => null, 'to' => 'Aiman R.'], $logs[0]->properties['assigned_to']);
        $this->assertSame(['from' => null, 'to' => $aiman->id], $logs[0]->properties['assignee_id']);
        $this->assertSame(['from' => 'Aiman R.', 'to' => 'Farah N.'], $logs[1]->properties['assigned_to']);
        $this->assertSame(['from' => $aiman->id, 'to' => $farah->id], $logs[1]->properties['assignee_id']);
        $this->assertSame($farah->id, $case->fresh()->assigned_to);
    }

    public function test_target_cell_states(): void
    {
        // Wednesday 11 November 2026, 14:00 MYT.
        $this->travelTo(Carbon::parse('2026-11-11 14:00', 'Asia/Kuala_Lumpur'));
        $now = now();

        $cases = [
            'ACK BREACHED' => $this->timed(AlertSeverity::Critical, 20, 15, TargetUnit::Minutes, 4 * 60),
            '80% USED' => $this->timed(AlertSeverity::High, 48, 1, TargetUnit::Hours, 24 * 60),
            'Ack in 12 min' => $this->timed(AlertSeverity::Critical, 3, 15, TargetUnit::Minutes, 4 * 60),
            'Resolve in 3.3 h' => $this->timed(AlertSeverity::Critical, 40, 15, TargetUnit::Minutes, 4 * 60, ['status' => CaseStatus::InProgress, 'acknowledged_at' => $now->copy()->subMinutes(35)]),
            'RESOLVE BREACHED' => $this->timed(AlertSeverity::Critical, 300, 15, TargetUnit::Minutes, 4 * 60, ['status' => CaseStatus::InProgress, 'acknowledged_at' => $now->copy()->subMinutes(290)]),
            'Met' => $this->timed(AlertSeverity::High, 120, 1, TargetUnit::Hours, 24 * 60, ['status' => CaseStatus::Resolved, 'acknowledged_at' => $now->copy()->subMinutes(100), 'resolved_at' => $now->copy()->subMinutes(10)]),
        ];

        // Medium, 3 working days from Wednesday 13:00: due Monday 13:00, about 5 calendar days away.
        $medium = $this->makeCase($this->clientA, 'Multiple tools on app-srv-03', [
            'severity' => AlertSeverity::Medium, 'status' => CaseStatus::InProgress,
            'opened_at' => $now->copy()->subHour(), 'acknowledged_at' => $now->copy()->subMinutes(30),
            'ack_due_at' => $now->copy()->addHours(3), 'ack_unit' => TargetUnit::Hours,
            'resolve_due_at' => Carbon::parse('2026-11-16 13:00', 'Asia/Kuala_Lumpur'), 'resolve_unit' => TargetUnit::WorkingDays,
        ]);
        $cases['Resolve in 5 d'] = $medium;

        foreach ($cases as $label => $case) {
            $this->assertSame($label, CaseTargetCell::for($case->fresh(), $now)->label, $case->title);
        }
        $this->assertTrue(CaseTargetCell::for($cases['ACK BREACHED']->fresh(), $now)->alarm);
        $this->assertTrue(CaseTargetCell::for($cases['80% USED']->fresh(), $now)->alarm);
        $this->assertFalse(CaseTargetCell::for($cases['Met']->fresh(), $now)->alarm);

        // A case from before Sprint 4 has no due times and shows a dash, not an error.
        $old = $this->makeCase($this->clientA, 'Before targets');
        $this->assertSame('—', CaseTargetCell::for($old->fresh(), $now)->label);

        $this->actingAsRole(Role::ItManager);
        $page = $this->get(route('cases.index'))->assertOk();
        foreach (array_keys($cases) as $label) {
            $page->assertSee($label);
        }

        // Target filter: breached cases only.
        $this->get(route('cases.index', ['target' => 'breached']))->assertOk()
            ->assertSee($cases['ACK BREACHED']->reference())
            ->assertSee($cases['RESOLVE BREACHED']->reference())
            ->assertDontSee($cases['Ack in 12 min']->reference())
            ->assertDontSee($cases['Met']->reference());
    }

    public function test_attention_filter_lists_the_cases_the_banner_counts(): void
    {
        $near = $this->makeCase($this->clientA, 'Near ack', ['status' => CaseStatus::Open, 'ack_flag' => 'near']);
        $late = $this->makeCase($this->clientA, 'Ack was breached', ['status' => CaseStatus::InProgress, 'ack_flag' => 'breached', 'resolve_flag' => 'none']);
        $done = $this->makeCase($this->clientA, 'Resolved late', ['status' => CaseStatus::Resolved, 'ack_flag' => 'breached']);

        $this->actingAsRole(Role::ItManager);
        $this->get(route('cases.index', ['target' => 'attention']))->assertOk()
            ->assertSee($near->reference())
            ->assertDontSee($late->reference())
            ->assertDontSee($done->reference());
    }

    public function test_new_cases_get_due_times_from_targets(): void
    {
        $this->travelTo(Carbon::parse('2026-11-13 17:00', 'Asia/Kuala_Lumpur')); // a Friday
        $service = app(IncidentService::class);

        $open = fn (?Client $client, AlertSeverity $severity) => DB::transaction(function () use ($service, $client, $severity) {
            $alert = ($client ? Alert::factory()->forClient($client) : Alert::factory()->internal())->create(['severity' => $severity]);

            return $service->open(RuleCode::R1, 'Test incident', $client?->id, collect([$alert]))->incidentCase;
        });

        $critical = $open($this->clientA, AlertSeverity::Critical);
        $this->assertSame('2026-11-13 17:15', $this->local($critical->ack_due_at));
        $this->assertSame('2026-11-13 21:00', $this->local($critical->resolve_due_at));
        $this->assertSame(TargetUnit::Minutes, $critical->ack_unit);
        $this->assertSame(TargetUnit::Hours, $critical->resolve_unit);

        // Working days skip the weekend; internal cases use the defaults.
        $low = $open(null, AlertSeverity::Low);
        $this->assertSame('2026-11-16 17:00', $this->local($low->ack_due_at));
        $this->assertSame(TargetUnit::WorkingDays, $low->ack_unit);

        // A client override wins for that client's new cases.
        $override = new ResponseTarget(['ack_value' => 5, 'ack_unit' => 'minutes', 'resolve_value' => 1, 'resolve_unit' => 'hours', 'reason' => 'Contract']);
        $override->forceFill(['client_id' => $this->clientB->id, 'severity' => 'critical'])->save();
        $b = $open($this->clientB, AlertSeverity::Critical);
        $this->assertSame('2026-11-13 17:05', $this->local($b->ack_due_at));
        $this->assertSame('2026-11-13 18:00', $this->local($b->resolve_due_at));
    }

    public function test_auditor_and_viewer_cannot_open_the_list(): void
    {
        $this->actingAsRole(Role::Auditor);
        $this->get(route('cases.index'))->assertForbidden();

        $this->actingAsRole(Role::ClientViewer, [$this->clientA]);
        $this->get(route('cases.index'))->assertForbidden();

        // A user with no role fails closed.
        $this->actingAs(User::factory()->twoFactorConfirmed()->create());
        $this->get(route('cases.index'))->assertForbidden();
    }

    private function analyst(string $name, Client $client): User
    {
        return User::factory()->withRole(Role::SocAnalyst)->forClients($client)->twoFactorConfirmed()->create(['name' => $name]);
    }

    private function makeCase(?Client $client, string $title, array $attributes = []): IncidentCase
    {
        $incident = Incident::factory()->create([
            'client_id' => $client?->id,
            'title' => $title,
            'severity' => $attributes['severity'] ?? AlertSeverity::Medium,
        ]);

        return IncidentCase::factory()->forIncident($incident)->create($attributes);
    }

    /** A case opened $ago minutes ago with an acknowledgement and a resolution target. */
    private function timed(AlertSeverity $severity, int $ago, int $ack, TargetUnit $ackUnit, int $resolveMinutes, array $attributes = []): IncidentCase
    {
        $opened = now()->subMinutes($ago);
        $ackMinutes = $ackUnit->calendarMinutes($ack) ?? 0;

        return $this->makeCase($this->clientA, $severity->value.' case opened '.$ago.' minutes ago', $attributes + [
            'severity' => $severity,
            'opened_at' => $opened,
            'ack_due_at' => $opened->copy()->addMinutes($ackMinutes), 'ack_unit' => $ackUnit,
            'resolve_due_at' => $opened->copy()->addMinutes($resolveMinutes), 'resolve_unit' => TargetUnit::Hours,
        ]);
    }

    private function local(Carbon $time): string
    {
        return $time->copy()->setTimezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i');
    }
}
