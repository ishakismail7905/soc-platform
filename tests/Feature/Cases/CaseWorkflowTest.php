<?php

namespace Tests\Feature\Cases;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Enums\TargetFlag;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\CaseEvidence;
use App\Models\CaseNote;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\CaseService;
use App\Services\IncidentService;
use App\Support\AuditEvent;
use App\Support\CaseTargetCell;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Case detail and the analyst's work on a case (wireframe 11, FR-7, FR-8): acknowledge, notes and
 * actions, evidence files, the client-data flag, resolve and print. Only the assignee may change a
 * case (Review Focus 1); evidence is never served inline (Review Focus 2).
 */
class CaseWorkflowTest extends TestCase
{
    /** A real 1x1 PNG, so the content check sees an image. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private Client $clientA;

    private Client $clientB;

    private User $nadia;

    private User $aiman;

    private User $farah;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-10 14:09', 'Asia/Kuala_Lumpur')); // a Tuesday
        $this->clientA = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->clientB = Client::factory()->create(['code' => 'CLB', 'name' => 'Client B']);
        $this->nadia = User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create(['name' => 'Nadia K.']);
        $this->aiman = $this->analyst('Aiman R.', $this->clientA);
        $this->farah = $this->analyst('Farah N.', $this->clientA);
    }

    public function test_acknowledge_sets_in_progress_and_ack_met(): void
    {
        $case = $this->assignedCase(AlertSeverity::Critical);

        $this->travel(7)->minutes();
        $this->actingAs($this->aiman)->get(route('cases.show', $case->id))->assertOk()->assertSee('Acknowledge');
        $this->post(route('cases.acknowledge', $case->id))->assertRedirect();

        $case->refresh();
        $this->assertSame(CaseStatus::InProgress, $case->status);
        $this->assertNotNull($case->acknowledged_at);
        $this->assertSame(TargetFlag::Met, $case->ack_flag);
        $log = ActivityLog::where('event', AuditEvent::CASE_ACKNOWLEDGED)->sole();
        $this->assertSame($case->id, $log->subject_id);
        $this->assertSame($this->aiman->id, $log->user_id);
        $this->assertSame(['from' => 'open', 'to' => 'in_progress'], $log->properties['status']);
        $this->assertSame('met', $log->properties['ack_flag']);

        $this->get(route('cases.show', $case->id))
            ->assertSee('Acknowledged by Aiman R. at 14:16')
            ->assertSee('within the 15-minute target');

        // Acknowledging twice is refused and not logged again.
        $this->post(route('cases.acknowledge', $case->id))->assertSessionHasErrors('case');
        $this->assertSame(1, ActivityLog::where('event', AuditEvent::CASE_ACKNOWLEDGED)->count());

        // Acknowledged after the 15 minutes: the target is recorded as breached.
        $late = $this->assignedCase(AlertSeverity::Critical);
        $this->travel(20)->minutes();
        $this->post(route('cases.acknowledge', $late->id))->assertRedirect();
        $this->assertSame(TargetFlag::Breached, $late->fresh()->ack_flag);
        $this->assertSame(CaseStatus::InProgress, $late->fresh()->status);
    }

    public function test_analyst_can_only_change_cases_assigned_to_them(): void
    {
        Storage::fake('local');
        $case = $this->assignedCase(AlertSeverity::High);
        $unassigned = $this->openCase($this->clientA, AlertSeverity::High);
        $before = (int) ActivityLog::max('id');

        // Farah sees the case (same client, D-1) but cannot touch it.
        $this->actingAs($this->farah)->get(route('cases.show', $case->id))->assertOk()
            ->assertDontSee('Add note or action taken')
            ->assertDontSee('Set status = Resolved');

        foreach ([$case, $unassigned] as $target) {
            $this->post(route('cases.acknowledge', $target->id))->assertForbidden();
            $this->post(route('cases.notes.store', $target->id), ['kind' => 'note', 'body' => 'Not my case'])->assertForbidden();
            $this->post(route('cases.evidence.store', $target->id), ['file' => $this->png('x.png')])->assertForbidden();
            $this->post(route('cases.client-data', $target->id), ['client_data_involved' => '1'])->assertForbidden();
            $this->post(route('cases.resolve', $target->id), $this->resolution())->assertForbidden();
            $this->get(route('cases.print', $target->id))->assertForbidden();
        }

        // The IT Manager reviews cases but does not work someone else's.
        $this->actingAs($this->nadia);
        $this->post(route('cases.acknowledge', $case->id))->assertForbidden();
        $this->post(route('cases.notes.store', $case->id), ['kind' => 'note', 'body' => 'Not mine'])->assertForbidden();

        $this->assertSame(CaseStatus::Open, $case->fresh()->status);
        $this->assertNull($case->fresh()->client_data_involved);
        $this->assertSame(0, CaseNote::count());
        $this->assertSame(0, CaseEvidence::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        // Nothing but the ACCESS_DENIED rows was written.
        $this->assertSame(0, ActivityLog::where('id', '>', $before)->where('event', '!=', AuditEvent::ACCESS_DENIED)->count());

        // The assignee can.
        $this->actingAs($this->aiman)->post(route('cases.acknowledge', $case->id))->assertRedirect();
        $this->post(route('cases.notes.store', $case->id), ['kind' => 'action', 'body' => 'Isolated fs-02 from the network'])->assertRedirect();
        $this->assertSame(1, CaseNote::count());

        // Once the case is reassigned, the previous assignee loses it at once.
        app(CaseService::class)->assign($case->fresh(), $this->farah, $this->nadia);
        $this->post(route('cases.notes.store', $case->id), ['kind' => 'note', 'body' => 'Still mine?'])->assertForbidden();
        $this->post(route('cases.resolve', $case->id), $this->resolution())->assertForbidden();
        $this->assertSame(1, CaseNote::count());
        $this->assertSame(CaseStatus::InProgress, $case->fresh()->status);
    }

    public function test_evidence_is_stored_privately_and_downloaded_safely(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $case = $this->assignedCase(AlertSeverity::Critical);
        $this->actingAs($this->aiman)->post(route('cases.acknowledge', $case->id));

        $this->post(route('cases.evidence.store', $case->id), ['file' => $this->png('edr_detection.png')])
            ->assertRedirect()->assertSessionHasNoErrors();
        $evidence = CaseEvidence::sole();
        $this->assertSame('edr_detection.png', $evidence->original_name);
        $this->assertSame('image/png', $evidence->mime);
        $this->assertSame(hash('sha256', base64_decode(self::PNG)), $evidence->sha256);
        $this->assertSame(strlen(base64_decode(self::PNG)), $evidence->size);
        $this->assertStringNotContainsString('edr_detection', $evidence->stored_path);
        Storage::disk('local')->assertExists($evidence->stored_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $log = ActivityLog::where('event', AuditEvent::CASE_EVIDENCE_ADDED)->sole();
        $this->assertSame($evidence->sha256, $log->properties['sha256']);
        $this->assertSame($case->id, $log->subject_id);

        // A log extract is fine too.
        $this->post(route('cases.evidence.store', $case->id), ['file' => UploadedFile::fake()->createWithContent('fs02_auth_extract.log', "2026-11-10 14:01 failed login from 203.0.113.9\n")])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, CaseEvidence::count());

        // Dangerous or mislabelled files are refused.
        $bad = [
            UploadedFile::fake()->createWithContent('report.html', '<html><script>alert(1)</script></html>'),
            UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;'),
            UploadedFile::fake()->createWithContent('screenshot.png', '<html><body><script>alert(1)</script></body></html>'),
            UploadedFile::fake()->createWithContent('notes.txt', base64_decode(self::PNG)),
            UploadedFile::fake()->createWithContent('huge.txt', str_repeat("a\n", 5 * 1024 * 1024 + 1)),
        ];
        foreach ($bad as $file) {
            $this->post(route('cases.evidence.store', $case->id), ['file' => $file])->assertSessionHasErrors('file');
        }
        $this->assertSame(2, CaseEvidence::count());
        $this->assertSame(2, ActivityLog::where('event', AuditEvent::CASE_EVIDENCE_ADDED)->count());

        // Download: always an attachment, never sniffed or rendered as its uploaded type; logged.
        $response = $this->get(route('cases.evidence.download', [$case->id, $evidence->id]));
        $response->assertOk();
        $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('edr_detection.png', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertSame(base64_decode(self::PNG), $response->streamedContent());
        $export = ActivityLog::where('event', AuditEvent::AUDIT_EXPORTED)->sole();
        $this->assertSame($evidence->id, $export->properties['evidence_id']);
        $this->assertSame($evidence->sha256, $export->properties['sha256']);
        $this->assertSame($case->reference(), $export->properties['case']);

        // Anyone who can view the case may download; another client's analyst gets the same 403 as a missing file.
        $this->actingAs($this->farah)->get(route('cases.evidence.download', [$case->id, $evidence->id]))->assertOk();
        $hafiz = $this->analyst('Hafiz M.', $this->clientB);
        $foreign = $this->actingAs($hafiz)->get(route('cases.evidence.download', [$case->id, $evidence->id]));
        $missing = $this->get(route('cases.evidence.download', [$case->id, 999999]));
        $foreign->assertForbidden();
        $missing->assertForbidden();
        $this->assertSame($missing->getContent(), $foreign->getContent());
        $ownMissing = $this->actingAs($this->aiman)->get(route('cases.evidence.download', [$case->id, 999999]))->assertForbidden();
        $this->assertSame($foreign->getContent(), $ownMissing->getContent());
        $this->get(route('cases.evidence.download', [$case->id, 'abc']))->assertForbidden();

        // Evidence of another case cannot be fetched through this case's URL.
        $other = $this->assignedCase(AlertSeverity::Low);
        $this->actingAs($this->aiman)->get(route('cases.evidence.download', [$other->id, $evidence->id]))->assertForbidden();

        // A hostile original name cannot break out of the Content-Disposition header or carry a path.
        $this->actingAs($this->aiman)->post(route('cases.evidence.store', $case->id), ['file' => $this->png('evil"; filename=run.html.png')])->assertSessionHasNoErrors();
        $hostile = CaseEvidence::latest('id')->first();
        $this->assertStringNotContainsString('"', $hostile->original_name);
        $this->assertStringNotContainsString(';', $hostile->original_name);
        $disposition = $this->get(route('cases.evidence.download', [$case->id, $hostile->id]))->headers->get('Content-Disposition');
        $this->assertSame(1, substr_count($disposition, 'filename='));

        // At most 20 files per case (D-4).
        for ($i = CaseEvidence::where('case_id', $case->id)->count(); $i < 20; $i++) {
            $this->post(route('cases.evidence.store', $case->id), ['file' => $this->png("shot{$i}.png")])->assertSessionHasNoErrors();
        }
        $this->post(route('cases.evidence.store', $case->id), ['file' => $this->png('one-too-many.png')])->assertSessionHasErrors('file');
        $this->assertSame(20, CaseEvidence::where('case_id', $case->id)->count());
    }

    public function test_resolve_requires_all_three_fields(): void
    {
        $case = $this->assignedCase(AlertSeverity::Critical);
        $this->actingAs($this->aiman);

        // Not acknowledged yet: Open cannot jump to Resolved.
        $this->post(route('cases.resolve', $case->id), $this->resolution())->assertSessionHasErrors('case');
        $this->assertSame(CaseStatus::Open, $case->fresh()->status);

        $this->post(route('cases.acknowledge', $case->id));
        $this->post(route('cases.resolve', $case->id), [])
            ->assertSessionHasErrors(['root_cause', 'resolution_summary', 'lessons_learned']);
        $this->post(route('cases.resolve', $case->id), ['root_cause' => 'Phishing', 'resolution_summary' => '   ', 'lessons_learned' => ''])
            ->assertSessionHasErrors(['resolution_summary', 'lessons_learned']);
        $this->assertSame(CaseStatus::InProgress, $case->fresh()->status);
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::CASE_RESOLVED)->count());

        $this->travel(2)->hours();
        $this->post(route('cases.resolve', $case->id), $this->resolution())->assertRedirect()->assertSessionHasNoErrors();
        $case->refresh();
        $this->assertSame(CaseStatus::Resolved, $case->status);
        $this->assertSame($this->aiman->id, $case->resolved_by);
        $this->assertNotNull($case->resolved_at);
        $this->assertSame('Malware dropped through a phishing attachment', $case->root_cause);
        $this->assertSame('Host isolated and cleaned; credentials reset', $case->resolution_summary);
        $this->assertSame('Block macro attachments at the mail gateway', $case->lessons_learned);
        $this->assertSame(TargetFlag::Met, $case->resolve_flag);
        $log = ActivityLog::where('event', AuditEvent::CASE_RESOLVED)->sole();
        $this->assertSame(['from' => 'in_progress', 'to' => 'resolved'], $log->properties['status']);

        // Resolved is final for the analyst: no second resolve.
        $this->post(route('cases.resolve', $case->id), $this->resolution())->assertSessionHasErrors('case');
        $this->assertSame(1, ActivityLog::where('event', AuditEvent::CASE_RESOLVED)->count());
    }

    public function test_timeline_and_audit_trail_tabs(): void
    {
        Storage::fake('local');
        $case = $this->assignedCase(AlertSeverity::Critical);
        $alert = Alert::where('incident_id', $case->incident_id)->sole();

        $this->travel(7)->minutes();
        $this->actingAs($this->aiman)->post(route('cases.acknowledge', $case->id));
        $this->travel(15)->minutes();
        $this->post(route('cases.evidence.store', $case->id), ['file' => $this->png('edr_detection.png')]);
        $this->travel(9)->minutes();
        $this->post(route('cases.notes.store', $case->id), ['kind' => 'note', 'body' => 'Isolated fs-02 from network; hash submitted to EDR sandbox'])->assertSessionHasNoErrors();
        $this->post(route('cases.client-data', $case->id), ['client_data_involved' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($case->fresh()->client_data_involved);
        $flag = ActivityLog::where('event', AuditEvent::CASE_CLIENT_DATA_FLAGGED)->sole();
        $this->assertSame(['from' => null, 'to' => true], $flag->properties['client_data_involved']);

        // Timeline: newest first, MYT times, notes, evidence and case events.
        $this->get(route('cases.show', $case->id))->assertOk()
            ->assertSee('Linked alerts (1)')
            ->assertSee('Evidence (1)')
            ->assertSee('Internal note (never shown to Client Viewer)')
            ->assertSeeInOrder([
                '14:40', 'Note: Isolated fs-02 from network; hash submitted to EDR sandbox', 'Aiman R.',
                '14:31', 'Evidence attached: edr_detection.png',
                '14:16', 'Acknowledged; status Open → In Progress',
                '14:09', 'Assigned to Aiman R. by Nadia K.',
                '14:09', 'Case opened',
            ])
            ->assertSee($alert->reference())
            ->assertSee('<progress', false)
            ->assertSee('Met · 7 min of 15 minutes');

        $this->get(route('cases.show', [$case->id, 'tab' => 'alerts']))->assertOk()->assertSee($alert->reference());
        $evidence = CaseEvidence::sole();
        $this->get(route('cases.show', [$case->id, 'tab' => 'evidence']))->assertOk()
            ->assertSee('edr_detection.png')
            ->assertSee(substr($evidence->sha256, 0, 16))
            ->assertSee(route('cases.evidence.download', [$case->id, $evidence->id]));

        // Audit trail: the case's own log rows with who, when and what changed.
        $this->get(route('cases.show', [$case->id, 'tab' => 'audit']))->assertOk()
            ->assertSee(AuditEvent::CASE_ASSIGN)
            ->assertSee(AuditEvent::CASE_ACKNOWLEDGED)
            ->assertSee(AuditEvent::CASE_EVIDENCE_ADDED)
            ->assertSee(AuditEvent::CASE_NOTE_ADDED)
            ->assertSee(AuditEvent::CASE_CLIENT_DATA_FLAGGED)
            ->assertSee('client data involved: — → yes')
            ->assertSee('Nadia K.');

        // The case reference links to the detail page from the alert, incident and list pages.
        $link = route('cases.show', $case->id);
        $this->get(route('alerts.show', $alert->id))->assertSee($link, false);
        $this->get(route('cases.index'))->assertSee($link, false);
        $this->actingAs($this->nadia)->get(route('incidents.show', $case->incident_id))->assertSee($link, false);
    }

    public function test_print_own_case_only(): void
    {
        $case = $this->assignedCase(AlertSeverity::High);
        $this->actingAs($this->aiman)->post(route('cases.notes.store', $case->id), ['kind' => 'action', 'body' => 'Reset the VPN account password']);

        $this->get(route('cases.show', $case->id))->assertSee('Print my case');
        $response = $this->get(route('cases.print', $case->id))->assertOk()
            ->assertSee($case->reference())
            ->assertSee('Action: Reset the VPN account password')
            ->assertSee('Client A');
        $this->assertStringNotContainsString(' style=', $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/', $response->getContent());

        $this->actingAs($this->farah)->get(route('cases.print', $case->id))->assertForbidden();
        $this->actingAs($this->nadia)->get(route('cases.print', $case->id))->assertForbidden();
        $this->actingAs($this->farah)->get(route('cases.show', $case->id))->assertDontSee('Print my case');
    }

    public function test_foreign_and_missing_case_identical_403(): void
    {
        $foreign = $this->openCase($this->clientB, AlertSeverity::High);
        $this->actingAs($this->aiman);

        $pairs = [
            [route('cases.show', $foreign->id), route('cases.show', 999999), route('cases.show', 'abc')],
            [route('cases.print', $foreign->id), route('cases.print', 999999), route('cases.print', 'abc')],
        ];
        foreach ($pairs as [$a, $b, $c]) {
            $first = $this->get($a)->assertForbidden()->getContent();
            $this->assertSame($first, $this->get($b)->assertForbidden()->getContent());
            $this->assertSame($first, $this->get($c)->assertForbidden()->getContent());
        }

        $posted = $this->post(route('cases.acknowledge', $foreign->id))->assertForbidden()->getContent();
        $this->assertSame($posted, $this->post(route('cases.acknowledge', 999999))->assertForbidden()->getContent());
        $this->assertSame(CaseStatus::Open, $foreign->fresh()->status);

        // Roles without cases.view cannot open a case at all.
        $this->actingAsRole(Role::ClientViewer, [$this->clientA]);
        $this->get(route('cases.show', $this->openCase($this->clientA, AlertSeverity::Low)->id))->assertForbidden();
    }

    public function test_severity_recalculation_recomputes_targets_from_timer_start(): void
    {
        $service = app(IncidentService::class);
        $case = $this->openCase($this->clientA, AlertSeverity::Medium);
        $this->assertEquals($case->opened_at, $case->timers_started_at);
        $this->assertSame('2026-11-10 18:09', $this->local($case->ack_due_at)); // Medium: 4 h

        // A Critical alert joins 10 minutes later: targets recalculated from the timer start.
        $this->travel(10)->minutes();
        DB::transaction(function () use ($service, $case) {
            $service->lockGroup($case->client_id);
            $service->attach($case->incident, collect([Alert::factory()->forClient($this->clientA)->create(['severity' => AlertSeverity::Critical])]), RuleCode::R1);
        });
        $case->refresh();
        $this->assertSame(AlertSeverity::Critical, $case->severity);
        $this->assertSame('2026-11-10 14:24', $this->local($case->ack_due_at));
        $this->assertSame('2026-11-10 18:09', $this->local($case->resolve_due_at));

        // An acknowledgement already met stays met when the severity drops.
        $low = $this->assignedCase(AlertSeverity::High);
        $this->travel(5)->minutes();
        $this->actingAs($this->aiman)->post(route('cases.acknowledge', $low->id));
        $ackDue = $low->fresh()->ack_due_at;
        $low->refresh()->forceFill(['severity' => AlertSeverity::Low])->save();
        app(CaseService::class)->refreshTargets($low);
        $low->save();
        $this->assertEquals($ackDue, $low->fresh()->ack_due_at);
        $this->assertSame(TargetFlag::Met, $low->fresh()->ack_flag);
        $this->assertSame('2026-11-19 14:19', $this->local($low->fresh()->resolve_due_at)); // 7 working days

        // A manually set severity is left alone by correlation (D-6).
        $manual = $this->openCase($this->clientA, AlertSeverity::Low);
        $manual->forceFill(['severity_manual' => true])->save();
        $due = $manual->ack_due_at;
        DB::transaction(function () use ($service, $manual) {
            $service->lockGroup($manual->client_id);
            $service->attach($manual->incident, collect([Alert::factory()->forClient($this->clientA)->create(['severity' => AlertSeverity::Critical])]), RuleCode::R1);
        });
        $this->assertSame(AlertSeverity::Low, $manual->fresh()->severity);
        $this->assertEquals($due, $manual->fresh()->ack_due_at);

        // The list's target cell counts from the timer start, not the open time.
        $reopened = $this->openCase($this->clientA, AlertSeverity::Critical);
        $reopened->forceFill(['opened_at' => now()->subHours(10), 'timers_started_at' => now()->subMinute(), 'ack_due_at' => now()->addMinutes(14)])->save();
        $this->assertSame('Ack in 14 min', CaseTargetCell::for($reopened->fresh())->label);
    }

    private function analyst(string $name, Client $client): User
    {
        return User::factory()->withRole(Role::SocAnalyst)->forClients($client)->twoFactorConfirmed()->create(['name' => $name]);
    }

    /** A case opened by the correlation service now, with one linked alert of this severity. */
    private function openCase(Client $client, AlertSeverity $severity): IncidentCase
    {
        $service = app(IncidentService::class);

        return DB::transaction(function () use ($service, $client, $severity) {
            $service->lockGroup($client->id);
            $alert = Alert::factory()->forClient($client)->create(['severity' => $severity, 'asset' => 'fs-02']);

            return $service->open(RuleCode::R1, 'Malware detected on file server', $client->id, collect([$alert]))->incidentCase;
        })->fresh();
    }

    /** A Client A case assigned to Aiman by Nadia. */
    private function assignedCase(AlertSeverity $severity): IncidentCase
    {
        $case = $this->openCase($this->clientA, $severity);

        return app(CaseService::class)->assign($case, $this->aiman, $this->nadia)->fresh();
    }

    private function png(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::PNG));
    }

    private function resolution(): array
    {
        return [
            'root_cause' => 'Malware dropped through a phishing attachment',
            'resolution_summary' => 'Host isolated and cleaned; credentials reset',
            'lessons_learned' => 'Block macro attachments at the mail gateway',
        ];
    }

    private function local(Carbon $time): string
    {
        return $time->copy()->setTimezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i');
    }
}
