<?php

namespace Tests\Feature\Cases;

use App\Enums\AlertSeverity;
use App\Enums\CaseNoteKind;
use App\Enums\CaseStatus;
use App\Enums\IncidentStatus;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Enums\TargetFlag;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\CaseNote;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\CaseService;
use App\Services\CorrelationEngine;
use App\Services\IncidentService;
use App\Support\AuditEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * IT Manager review (wireframe 12, FR-7, FR-8): close or return a resolved case, change severity
 * (D-6), record the client notification, and reopen a closed case (D-5). Every status change goes
 * through CaseService::transition, which refuses anything not in its table (Review Focus 3).
 */
class CaseReviewTest extends TestCase
{
    private Client $clientA;

    private User $nadia;

    private User $aiman;

    private User $farah;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-10 14:09', 'Asia/Kuala_Lumpur')); // a Tuesday
        $this->clientA = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->nadia = User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create(['name' => 'Nadia K.']);
        $this->aiman = $this->analyst('Aiman R.');
        $this->farah = $this->analyst('Farah N.');
    }

    public function test_review_warns_about_alerts_that_joined_after_resolution(): void
    {
        $case = $this->resolvedCase(AlertSeverity::High);
        $this->actingAs($this->nadia)->get(route('cases.show', $case->id))->assertOk()->assertDontSee('joined this case after it was resolved');

        $this->travel(1)->hours();
        foreach ([1, 2] as $n) {
            Alert::factory()->create(['client_id' => $this->clientA->id, 'incident_id' => $case->incident_id, 'status' => 'linked',
                'detected_at' => now(), 'received_at' => now()]);
        }

        $this->get(route('cases.show', $case->id))->assertOk()
            ->assertSee('2 alerts joined this case after it was resolved.')->assertSee('Check them before closing.');
    }

    public function test_analyst_is_told_about_alerts_that_join_after_acknowledgement_until_they_write_a_note(): void
    {
        $service = app(CaseService::class);
        $case = $service->acknowledge($this->assignedCase(AlertSeverity::High), $this->aiman);
        $page = route('cases.show', $case->id);
        $this->actingAs($this->aiman)->get($page)->assertOk()->assertDontSee('since it was last worked on');

        $this->travel(1)->hours();
        Alert::factory()->create(['client_id' => $this->clientA->id, 'incident_id' => $case->incident_id, 'status' => 'linked',
            'detected_at' => now(), 'received_at' => now()]);
        $this->get($page)->assertSee('1 new alert joined this case since it was last worked on.');
        $this->get(route('dashboard'))->assertSee('1 new alert</span>', false);

        $this->travel(1)->minutes();
        $this->post(route('cases.notes.store', $case->id), ['kind' => 'note', 'body' => 'Same attacker, checked.'])->assertSessionHasNoErrors();
        $this->get($page)->assertDontSee('since it was last worked on');
        $this->get(route('dashboard'))->assertDontSee('1 new alert</span>', false);
    }

    public function test_severity_message_mentions_targets_only_for_running_cases(): void
    {
        $this->actingAs($this->nadia);
        $resolved = $this->resolvedCase(AlertSeverity::High);
        $this->post(route('cases.severity', $resolved->id), ['severity' => 'low', 'reason' => 'Contained'])
            ->assertSessionHas('status', fn ($m) => ! str_contains($m, 'recalculated'));

        $open = $this->assignedCase(AlertSeverity::High);
        $this->post(route('cases.severity', $open->id), ['severity' => 'low', 'reason' => 'Contained'])
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'response targets recalculated'));
    }

    public function test_close_and_return_with_comment(): void
    {
        $case = $this->resolvedCase(AlertSeverity::High);

        $this->actingAs($this->nadia)->get(route('cases.show', $case->id))->assertOk()
            ->assertSee('Resolution submitted by analyst')
            ->assertSee('Malware dropped through a phishing attachment')
            ->assertSee('Resolution accepted?')
            ->assertSee('Yes, close case (status = Closed)')
            ->assertSee('No, return to analyst')
            ->assertSee('Generate incident report');

        // Returning needs a comment for the analyst.
        $this->post(route('cases.return', $case->id), ['comment' => ''])->assertSessionHasErrors('comment');
        $this->assertSame(CaseStatus::Resolved, $case->fresh()->status);
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::CASE_RETURNED)->count());

        $this->post(route('cases.return', $case->id), ['comment' => 'Confirm no other hosts were scanned'])->assertRedirect();
        $case->refresh();
        $this->assertSame(CaseStatus::InProgress, $case->status);
        $this->assertNull($case->resolved_at);
        $this->assertSame(TargetFlag::None, $case->resolve_flag);
        $note = CaseNote::sole();
        $this->assertSame(CaseNoteKind::ReturnComment, $note->kind);
        $this->assertSame('Confirm no other hosts were scanned', $note->body);
        $this->assertSame($this->nadia->id, $note->user_id);
        $log = ActivityLog::where('event', AuditEvent::CASE_RETURNED)->sole();
        $this->assertSame($case->id, $log->subject_id);
        $this->assertSame($this->nadia->id, $log->user_id);
        $this->assertSame(['from' => 'resolved', 'to' => 'in_progress'], $log->properties['status']);
        $this->assertSame($note->id, $log->properties['note_id']);

        // The analyst sees the comment and resolves again; the first resolution stays in the log.
        $this->actingAs($this->aiman)->get(route('cases.show', $case->id))->assertOk()
            ->assertSee('Returned by IT Manager: Confirm no other hosts were scanned')
            ->assertSee('Set status = Resolved');
        $this->post(route('cases.resolve', $case->id), ['root_cause' => 'Phishing attachment opened on fs-02'] + $this->resolution())->assertRedirect();
        $this->assertSame(CaseStatus::Resolved, $case->fresh()->status);
        $resolved = ActivityLog::where('event', AuditEvent::CASE_RESOLVED)->orderByDesc('id')->first();
        $this->assertSame('Malware dropped through a phishing attachment', $resolved->properties['previous_resolution']['root_cause']);

        // Closing: Resolved → Closed, the incident closes too.
        $this->actingAs($this->nadia)->post(route('cases.close', $case->id))->assertRedirect();
        $case->refresh();
        $this->assertSame(CaseStatus::Closed, $case->status);
        $this->assertSame($this->nadia->id, $case->closed_by);
        $this->assertNotNull($case->closed_at);
        $this->assertSame(IncidentStatus::Closed, $case->incident->status);
        $log = ActivityLog::where('event', AuditEvent::CASE_CLOSED)->sole();
        $this->assertSame(['from' => 'resolved', 'to' => 'closed'], $log->properties['status']);
        $this->assertSame($this->nadia->id, $log->user_id);
        $this->get(route('cases.show', $case->id))->assertOk()->assertSee('Reopen case')->assertDontSee('Resolution accepted?');
    }

    public function test_new_alerts_form_a_new_incident_after_close(): void
    {
        $ip = '203.0.113.7';
        $first = $this->arrive($ip, 'web-01');
        $second = $this->arrive($ip, 'web-02');
        $first->refresh();
        $this->assertNotNull($second->incident_id);
        $this->assertSame($first->incident_id, $second->incident_id);
        $case = IncidentCase::where('incident_id', $first->incident_id)->sole();

        $service = app(CaseService::class);
        $service->assign($case, $this->aiman, $this->nadia);
        $service->acknowledge($case, $this->aiman);
        $service->resolve($case, $this->resolution(), $this->aiman);
        $service->close($case, $this->nadia);

        $third = $this->arrive($ip, 'web-03');
        $fourth = $this->arrive($ip, 'web-04');
        $this->assertNotNull($fourth->incident_id);
        $this->assertNotSame($first->incident_id, $fourth->incident_id);
        $this->assertSame($third->fresh()->incident_id, $fourth->incident_id);
        $this->assertSame(CaseStatus::Closed, $case->fresh()->status);
    }

    public function test_status_machine_refuses_illegal_transitions(): void
    {
        $service = app(CaseService::class);
        $open = $this->assignedCase(AlertSeverity::High);
        $inProgress = $service->acknowledge($this->assignedCase(AlertSeverity::High), $this->aiman)->fresh();
        $closed = $this->closedCase(AlertSeverity::High);
        $merged = $this->openCase(AlertSeverity::Medium);
        $merged->forceFill(['status' => CaseStatus::Merged])->save();
        $dismissed = $this->openCase(AlertSeverity::Medium);
        $dismissed->forceFill(['status' => CaseStatus::Dismissed])->save();
        $before = (int) ActivityLog::max('id');

        $refused = [
            'Open → Resolved' => [$open, CaseStatus::Resolved, $this->aiman, $this->resolution()],
            'Open → Closed' => [$open, CaseStatus::Closed, $this->nadia, []],
            'Resolve by someone other than the assignee' => [$inProgress, CaseStatus::Resolved, $this->farah, $this->resolution()],
            'Resolve by the IT Manager who is not the assignee' => [$inProgress, CaseStatus::Resolved, $this->nadia, $this->resolution()],
            'In Progress → Closed' => [$inProgress, CaseStatus::Closed, $this->nadia, []],
            'Closed → Resolved' => [$closed, CaseStatus::Resolved, $this->aiman, $this->resolution()],
            'Closed → In Progress' => [$closed, CaseStatus::InProgress, $this->nadia, ['comment' => 'Look again']],
            'Reopen by an analyst' => [$closed, CaseStatus::Open, $this->aiman, []],
            'Reopen a merged case' => [$merged, CaseStatus::Open, $this->nadia, []],
            'Reopen a dismissed case' => [$dismissed, CaseStatus::Open, $this->nadia, []],
            'Close a merged case' => [$merged, CaseStatus::Closed, $this->nadia, []],
            'Open → Open' => [$open, CaseStatus::Open, $this->nadia, []],
        ];
        foreach ($refused as $label => [$case, $to, $actor, $context]) {
            $status = $case->fresh()->status;
            try {
                $service->transition($case, $to, $actor, $context);
                $this->fail("{$label} was allowed");
            } catch (ValidationException $e) {
                $message = collect($e->errors())->flatten()->first();
                $this->assertStringContainsString('Nothing was changed', $message, $label);
                $this->assertStringContainsString($case->reference(), $message, $label);
            }
            $this->assertSame($status, $case->fresh()->status, $label);
        }

        // The same through the IT Manager's buttons.
        $this->actingAs($this->nadia);
        $this->post(route('cases.close', $open->id))->assertSessionHasErrors('case');
        $this->post(route('cases.return', $open->id), ['comment' => 'Look again'])->assertSessionHasErrors('case');
        $this->post(route('cases.reopen', $inProgress->id))->assertSessionHasErrors('case');
        $this->post(route('cases.reopen', $merged->id))->assertSessionHasErrors('case');
        $this->post(route('cases.close', $closed->id))->assertSessionHasErrors('case');

        $this->assertSame(CaseStatus::Open, $open->fresh()->status);
        $this->assertSame(CaseStatus::InProgress, $inProgress->fresh()->status);
        $this->assertSame(CaseStatus::Closed, $closed->fresh()->status);
        $this->assertSame(CaseStatus::Merged, $merged->fresh()->status);
        $this->assertSame(CaseStatus::Dismissed, $dismissed->fresh()->status);
        $this->assertSame(0, CaseNote::count());
        $this->assertSame(0, ActivityLog::where('id', '>', $before)->count());
    }

    public function test_severity_change_recalculates_targets_and_stops_auto_recalc(): void
    {
        $case = $this->openCase(AlertSeverity::Low); // Low: 1 working day / 7 working days
        $start = $case->timerStart();
        $this->travel(30)->minutes();

        $this->actingAs($this->nadia)->get(route('cases.show', $case->id))->assertOk()->assertSee('Change severity');
        $this->post(route('cases.severity', $case->id), ['severity' => 'critical', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->post(route('cases.severity', $case->id), ['severity' => 'low', 'reason' => 'No change'])->assertSessionHasErrors('severity');
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::CASE_SEVERITY_CHANGED)->count());

        $this->post(route('cases.severity', $case->id), ['severity' => 'critical', 'reason' => 'Payroll server holds client data'])->assertRedirect();
        $case->refresh();
        $this->assertSame(AlertSeverity::Critical, $case->severity);
        $this->assertTrue($case->severity_manual);
        // Critical is 15 min / 4 h, counted from when the timers started (D-6), not from the change.
        $this->assertSame($start->copy()->addMinutes(15)->toIso8601String(), $case->ack_due_at->toIso8601String());
        $this->assertSame($start->copy()->addHours(4)->toIso8601String(), $case->resolve_due_at->toIso8601String());
        $this->assertSame(TargetFlag::None, $case->ack_flag);
        $log = ActivityLog::where('event', AuditEvent::CASE_SEVERITY_CHANGED)->sole();
        $this->assertSame(['from' => 'low', 'to' => 'critical'], $log->properties['severity']);
        $this->assertSame('Payroll server holds client data', $log->properties['reason']);
        $this->assertSame($this->nadia->id, $log->user_id);

        // Correlation no longer moves this case's severity, even when the incident's changes.
        $incident = $case->incident;
        DB::transaction(function () use ($incident) {
            $service = app(IncidentService::class);
            $service->lockGroup($this->clientA->id);
            $more = Alert::factory()->forClient($this->clientA)->create(['severity' => AlertSeverity::High]);
            $service->attach($incident, collect([$more]), RuleCode::R1);
        });
        $this->assertSame(AlertSeverity::High, $incident->fresh()->severity);
        $this->assertSame(AlertSeverity::Critical, $case->fresh()->severity);
        $this->assertSame($case->ack_due_at->toIso8601String(), $case->fresh()->ack_due_at->toIso8601String());

        // Analysts cannot change severity.
        $this->actingAs($this->aiman)->post(route('cases.severity', $case->id), ['severity' => 'low', 'reason' => 'Mine'])->assertForbidden();
        $this->assertSame(AlertSeverity::Critical, $case->fresh()->severity);
    }

    public function test_client_notified_recorded_only_when_data_involved(): void
    {
        $case = $this->assignedCase(AlertSeverity::High);
        $this->actingAs($this->nadia);

        // Not assessed yet, then No: nothing to record.
        $this->post(route('cases.client-notified', $case->id), ['notified_at' => '2026-11-10T14:00'])->assertSessionHasErrors('notified_at');
        app(CaseService::class)->flagClientData($case, false, $this->aiman);
        $this->post(route('cases.client-notified', $case->id), ['notified_at' => '2026-11-10T14:00'])->assertSessionHasErrors('notified_at');
        $this->assertNull($case->fresh()->client_notified_at);
        $this->get(route('cases.show', $case->id))->assertSee('Client notification')->assertSee('No (set by analyst)');

        app(CaseService::class)->flagClientData($case, true, $this->aiman);
        // Not in the future, not before the case opened.
        $this->post(route('cases.client-notified', $case->id), ['notified_at' => '2026-11-10T15:30'])->assertSessionHasErrors('notified_at');
        $this->post(route('cases.client-notified', $case->id), ['notified_at' => '2026-11-09T09:00'])->assertSessionHasErrors('notified_at');
        $this->post(route('cases.client-notified', $case->id), ['notified_at' => 'yesterday'])->assertSessionHasErrors('notified_at');
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::CASE_CLIENT_NOTIFIED)->count());

        $this->travel(2)->hours();
        $this->post(route('cases.client-notified', $case->id), ['notified_at' => '2026-11-10T15:30'])->assertRedirect();
        $case->refresh();
        $this->assertSame('2026-11-10 15:30', $case->client_notified_at->copy()->setTimezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i'));
        $this->assertSame($this->nadia->id, $case->client_notified_by);
        $log = ActivityLog::where('event', AuditEvent::CASE_CLIENT_NOTIFIED)->sole();
        $this->assertSame($case->id, $log->subject_id);
        $this->assertNull($log->properties['client_notified_at']['from']);
        $this->assertStringStartsWith('2026-11-10 15:30', $log->properties['client_notified_at']['to']);
        $this->get(route('cases.show', $case->id))->assertSee('Yes · 10 Nov 2026 15:30 MYT');

        // Recording the same time again changes nothing.
        $this->post(route('cases.client-notified', $case->id), ['notified_at' => '2026-11-10T15:30'])->assertSessionHasErrors('notified_at');
        $this->assertSame(1, ActivityLog::where('event', AuditEvent::CASE_CLIENT_NOTIFIED)->count());

        // The analyst flags; only the IT Manager records the notification.
        $this->actingAs($this->aiman)->post(route('cases.client-notified', $case->id), ['notified_at' => '2026-11-10T15:45'])->assertForbidden();
    }

    public function test_reopen_gives_fresh_targets_and_clears_assignment(): void
    {
        $case = $this->closedCase(AlertSeverity::Critical);
        $openedAt = $case->opened_at->toIso8601String();
        $this->travelTo(Carbon::parse('2026-11-13 10:00', 'Asia/Kuala_Lumpur'));

        $this->actingAs($this->nadia)->post(route('cases.reopen', $case->id))->assertRedirect();
        $case->refresh();
        $this->assertSame(CaseStatus::Open, $case->status);
        $this->assertNull($case->assigned_to);
        $this->assertNull($case->assigned_by);
        $this->assertNull($case->assigned_at);
        $this->assertNull($case->acknowledged_at);
        $this->assertNull($case->resolved_at);
        $this->assertNull($case->closed_at);
        $this->assertSame(1, $case->reopened_count);
        $this->assertSame($openedAt, $case->opened_at->toIso8601String());
        $this->assertSame(now()->toIso8601String(), $case->timers_started_at->toIso8601String());
        $this->assertSame(now()->addMinutes(15)->toIso8601String(), $case->ack_due_at->toIso8601String());
        $this->assertSame(now()->addHours(4)->toIso8601String(), $case->resolve_due_at->toIso8601String());
        $this->assertSame(TargetFlag::None, $case->ack_flag);
        $this->assertSame(TargetFlag::None, $case->resolve_flag);
        $this->assertSame(IncidentStatus::Open, $case->incident->status);

        $log = ActivityLog::where('event', AuditEvent::CASE_REOPENED)->sole();
        $this->assertSame(['from' => 'closed', 'to' => 'open'], $log->properties['status']);
        $this->assertSame(['from' => 'Aiman R.', 'to' => null], $log->properties['assigned_to']);
        $this->assertSame(1, $log->properties['reopened_count']);
        $this->assertSame($this->nadia->id, $log->user_id);

        // Back to assignment; reopening an open case is refused.
        $this->post(route('cases.reopen', $case->id))->assertSessionHasErrors('case');
        $this->post(route('cases.assign', $case->id), ['assignee_id' => $this->farah->id])->assertRedirect();
        $this->assertSame($this->farah->id, $case->fresh()->assigned_to);
        $this->get(route('cases.show', $case->id))->assertOk()->assertDontSee('Reopen case');
    }

    public function test_only_it_manager_reviews(): void
    {
        $resolved = $this->resolvedCase(AlertSeverity::High);
        $closed = $this->closedCase(AlertSeverity::High);
        $auditor = User::factory()->withRole(Role::Auditor)->twoFactorConfirmed()->create();
        $before = (int) ActivityLog::max('id');

        foreach ([$this->aiman, $this->farah, $auditor] as $user) {
            $this->actingAs($user);
            $this->post(route('cases.close', $resolved->id))->assertForbidden();
            $this->post(route('cases.return', $resolved->id), ['comment' => 'Again'])->assertForbidden();
            $this->post(route('cases.severity', $resolved->id), ['severity' => 'low', 'reason' => 'x'])->assertForbidden();
            $this->post(route('cases.client-notified', $resolved->id), ['notified_at' => '2026-11-10T14:00'])->assertForbidden();
            $this->post(route('cases.reopen', $closed->id))->assertForbidden();
        }
        $this->actingAs($this->aiman)->get(route('cases.show', $resolved->id))->assertOk()
            ->assertDontSee('Resolution accepted?')
            ->assertDontSee('No, return to analyst')
            ->assertDontSee('Reopen case');

        $this->assertSame(CaseStatus::Resolved, $resolved->fresh()->status);
        $this->assertSame(CaseStatus::Closed, $closed->fresh()->status);
        // Nothing about the cases was written (fifteen denials in a row do raise the Sprint 3 access-denied alert).
        $this->assertSame([], ActivityLog::where('id', '>', $before)->where('event', 'like', 'CASE\\_%')->pluck('event')->all());

        // A missing case and a non-numeric id are the same 403 for the IT Manager.
        $this->actingAs($this->nadia);
        $missing = $this->post(route('cases.close', 999999))->assertForbidden()->getContent();
        $this->assertSame($missing, $this->post(route('cases.close', 'abc'))->assertForbidden()->getContent());
        $this->post(route('cases.close', $resolved->id))->assertRedirect();
        $this->assertSame(CaseStatus::Closed, $resolved->fresh()->status);
    }

    private function analyst(string $name): User
    {
        return User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA)->twoFactorConfirmed()->create(['name' => $name]);
    }

    private function openCase(AlertSeverity $severity): IncidentCase
    {
        $service = app(IncidentService::class);

        return DB::transaction(function () use ($service, $severity) {
            $service->lockGroup($this->clientA->id);
            $alert = Alert::factory()->forClient($this->clientA)->create(['severity' => $severity, 'asset' => 'fs-02']);

            return $service->open(RuleCode::R1, 'Malware detected on file server', $this->clientA->id, collect([$alert]))->incidentCase;
        })->fresh();
    }

    private function assignedCase(AlertSeverity $severity): IncidentCase
    {
        return app(CaseService::class)->assign($this->openCase($severity), $this->aiman, $this->nadia)->fresh();
    }

    private function resolvedCase(AlertSeverity $severity): IncidentCase
    {
        $service = app(CaseService::class);
        $case = $service->acknowledge($this->assignedCase($severity), $this->aiman);

        return $service->resolve($case, $this->resolution(), $this->aiman)->fresh();
    }

    private function closedCase(AlertSeverity $severity): IncidentCase
    {
        return app(CaseService::class)->close($this->resolvedCase($severity), $this->nadia)->fresh();
    }

    private function arrive(string $ip, string $asset): Alert
    {
        $alert = Alert::factory()->create([
            'client_id' => $this->clientA->id, 'event_type' => 'other', 'asset' => $asset, 'source_tool' => 'Tool-A',
            'severity' => 'low', 'source_ip' => $ip, 'destination_ip' => null,
            'detected_at' => now(), 'received_at' => now(),
        ]);
        app(CorrelationEngine::class)->process($alert);

        return $alert->fresh();
    }

    private function resolution(): array
    {
        return [
            'root_cause' => 'Malware dropped through a phishing attachment',
            'resolution_summary' => 'Host isolated and cleaned; credentials reset',
            'lessons_learned' => 'Block macro attachments at the mail gateway',
        ];
    }
}
