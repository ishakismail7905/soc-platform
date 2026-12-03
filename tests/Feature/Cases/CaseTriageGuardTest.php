<?php

namespace Tests\Feature\Cases;

use App\Enums\CaseStatus;
use App\Enums\IncidentStatus;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Enums\TargetFlag;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\CaseEvidence;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\CaseService;
use App\Services\IncidentService;
use App\Services\TriageService;
use App\Support\AuditEvent;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Final review fixes: triage (merge, split, move, false positive) cannot get round the case status
 * machine or the assignee (I-1); the person who resolved a case cannot approve it (I-2); automatic
 * severity changes lock the case row (F3); the private disk is not served over HTTP (F4); evidence
 * is checked against its recorded size and SHA-256 before it is sent (F6).
 */
class CaseTriageGuardTest extends TestCase
{
    private const REASON = 'Same attacker campaign across the web tier';

    private Client $client;

    private User $nadia;

    private User $aiman;

    private User $farah;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-10 14:09', 'Asia/Kuala_Lumpur'));
        $this->client = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->nadia = User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create(['name' => 'Nadia K.']);
        $this->aiman = User::factory()->withRole(Role::SocAnalyst)->forClients($this->client)->twoFactorConfirmed()->create(['name' => 'Aiman R.']);
        $this->farah = User::factory()->withRole(Role::SocAnalyst)->forClients($this->client)->twoFactorConfirmed()->create(['name' => 'Farah N.']);
    }

    public function test_merge_respects_case_status_and_assignee(): void
    {
        $target = $this->incident(['medium']);

        // A Resolved case waits for IT Manager review: nobody can merge it away, not even the IT Manager.
        $resolved = $this->incident(['high']);
        $this->resolve($resolved);
        foreach ([$this->farah, $this->aiman, $this->nadia] as $user) {
            $this->refused(fn () => $this->incidents()->merge($resolved->fresh(), $target->fresh(), self::REASON, $user), 'is Resolved; it is handled through case review');
        }
        $this->assertSame(CaseStatus::Resolved, $resolved->incidentCase->fresh()->status);
        $this->assertSame(IncidentStatus::Open, $resolved->fresh()->status);

        // In Progress with Aiman: Farah cannot merge it away, through the page or the service.
        $mine = $this->incident(['high']);
        $this->acknowledge($mine);
        $this->actingAs($this->farah)->post(route('incidents.merge', $mine->id), ['target_id' => $target->id, 'reason' => self::REASON])
            ->assertSessionHasErrors();
        $this->assertSame(CaseStatus::InProgress, $mine->incidentCase->fresh()->status);
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::INCIDENT_MERGED)->count());

        // The assignee can.
        $this->incidents()->merge($mine->fresh(), $target->fresh(), self::REASON, $this->aiman);
        $case = $mine->incidentCase->fresh();
        $this->assertSame(CaseStatus::Merged, $case->status);
        $log = $this->caseLog(AuditEvent::CASE_MERGED, $case);
        $this->assertSame($this->aiman->id, $log->user_id);
        $this->assertSame(['from' => 'in_progress', 'to' => 'merged'], $log->properties['status']);
        $this->assertSame($target->incidentCase->reference(), $log->properties['merged_into']);

        // So can an IT Manager (cases.assign), and anyone with alerts.triage on an unassigned Open case.
        $assigned = $this->incident(['high']);
        $this->assign($assigned);
        $this->incidents()->merge($assigned->fresh(), $target->fresh(), self::REASON, $this->nadia);
        $this->assertSame(CaseStatus::Merged, $assigned->incidentCase->fresh()->status);
        $this->assertSame($this->nadia->id, $this->caseLog(AuditEvent::CASE_MERGED, $assigned->incidentCase)->user_id);

        $free = $this->incident(['high']);
        $this->incidents()->merge($free->fresh(), $target->fresh(), self::REASON, $this->farah);
        $this->assertSame(CaseStatus::Merged, $free->incidentCase->fresh()->status);

        // The target took on High from the merged alerts: an automatic severity change on its case, logged.
        $severity = $this->caseLog(AuditEvent::CASE_SEVERITY_CHANGED, $target->incidentCase);
        $this->assertTrue($severity->properties['automatic']);
        $this->assertSame(['from' => 'medium', 'to' => 'high'], $severity->properties['severity']);
        $this->assertSame($this->aiman->id, $severity->user_id);

        // Merging into a Resolved case is refused too: it would change a case waiting for review.
        $other = $this->incident(['low']);
        $this->refused(fn () => $this->incidents()->merge($other->fresh(), $resolved->fresh(), self::REASON, $this->nadia), 'is Resolved; it is handled through case review');
    }

    public function test_split_respects_case_status_and_assignee(): void
    {
        $resolved = $this->incident(['low', 'high']);
        $this->resolve($resolved);
        $this->refused(fn () => $this->incidents()->split($resolved->fresh(), [$this->alertsOf($resolved)[1]], self::REASON, $this->nadia), 'is Resolved; it is handled through case review');
        $this->assertSame(2, $resolved->alerts()->count());

        $mine = $this->incident(['low', 'medium', 'high']);
        $this->acknowledge($mine);
        $ids = $this->alertsOf($mine);
        $this->refused(fn () => $this->incidents()->split($mine->fresh(), [$ids[2]], self::REASON, $this->farah), 'assigned to Aiman R.');
        $this->assertSame(3, $mine->alerts()->count());

        // The assignee splits the High alert out: the case drops to Medium, logged as automatic.
        $this->incidents()->split($mine->fresh(), [$ids[2]], self::REASON, $this->aiman);
        $case = $mine->incidentCase->fresh();
        $this->assertSame('medium', $case->severity->value);
        $log = $this->caseLog(AuditEvent::CASE_SEVERITY_CHANGED, $case);
        $this->assertTrue($log->properties['automatic']);
        $this->assertSame(['from' => 'high', 'to' => 'medium'], $log->properties['severity']);
        $this->assertSame($this->aiman->id, $log->user_id);

        // The IT Manager may split an assigned case.
        $this->incidents()->split($mine->fresh(), [$ids[1]], self::REASON, $this->nadia);
        $this->assertSame(1, $mine->alerts()->count());
    }

    public function test_move_respects_case_status_and_assignee(): void
    {
        $target = $this->incident(['low']);

        $resolved = $this->incident(['low', 'high']);
        $this->resolve($resolved);
        $this->refused(fn () => $this->incidents()->move($resolved->fresh(), $target->fresh(), [$this->alertsOf($resolved)[1]], self::REASON, $this->nadia), 'is Resolved; it is handled through case review');
        // Moving alerts into a Resolved case is refused as well.
        $free = $this->incident(['medium']);
        $this->refused(fn () => $this->incidents()->move($free->fresh(), $resolved->fresh(), $this->alertsOf($free), self::REASON, $this->nadia), 'is Resolved; it is handled through case review');

        $mine = $this->incident(['low', 'high']);
        $this->acknowledge($mine);
        $ids = $this->alertsOf($mine);
        $this->actingAs($this->farah)->post(route('incidents.move', $mine->id), ['alerts' => [$ids[1]], 'target_id' => $target->id, 'reason' => self::REASON])
            ->assertSessionHasErrors();
        $this->assertSame(2, $mine->alerts()->count());

        // The assignee moves the High alert away: own case drops, target rises, both logged as automatic.
        $this->incidents()->move($mine->fresh(), $target->fresh(), [$ids[1]], self::REASON, $this->aiman);
        $this->assertSame(['from' => 'high', 'to' => 'low'], $this->caseLog(AuditEvent::CASE_SEVERITY_CHANGED, $mine->incidentCase)->properties['severity']);
        $this->assertSame(['from' => 'low', 'to' => 'high'], $this->caseLog(AuditEvent::CASE_SEVERITY_CHANGED, $target->incidentCase)->properties['severity']);

        // The IT Manager moves the last alert: the emptied case is merged through CaseService.
        $this->incidents()->move($mine->fresh(), $target->fresh(), [$ids[0]], self::REASON, $this->nadia);
        $case = $mine->incidentCase->fresh();
        $this->assertSame(CaseStatus::Merged, $case->status);
        $this->assertSame($this->nadia->id, $this->caseLog(AuditEvent::CASE_MERGED, $case)->user_id);
    }

    public function test_false_positive_respects_case_status_and_assignee(): void
    {
        $resolved = $this->incident(['high']);
        $this->resolve($resolved);
        $alert = Alert::find($this->alertsOf($resolved)[0]);
        $this->refused(fn () => $this->triage()->markFalsePositive($alert, 'Approved penetration test', $this->nadia), 'is Resolved; it is handled through case review');
        $this->assertSame('linked', $alert->fresh()->status);
        $this->assertSame(CaseStatus::Resolved, $resolved->incidentCase->fresh()->status);

        // Farah cannot dismiss Aiman's case by marking its only alert a false positive.
        $mine = $this->incident(['high']);
        $this->acknowledge($mine);
        $only = Alert::find($this->alertsOf($mine)[0]);
        $this->actingAs($this->farah)->post(route('alerts.false-positive', $only->id), ['reason' => 'Approved penetration test'])
            ->assertSessionHasErrors();
        $this->assertSame('linked', $only->fresh()->status);
        $this->assertSame(CaseStatus::InProgress, $mine->incidentCase->fresh()->status);

        // The assignee can: the case is dismissed through CaseService with a CASE_DISMISSED row.
        $this->triage()->markFalsePositive($only->fresh(), 'Approved penetration test', $this->aiman);
        $case = $mine->incidentCase->fresh();
        $this->assertSame(CaseStatus::Dismissed, $case->status);
        $log = $this->caseLog(AuditEvent::CASE_DISMISSED, $case);
        $this->assertSame($this->aiman->id, $log->user_id);
        $this->assertSame(['from' => 'in_progress', 'to' => 'dismissed'], $log->properties['status']);

        // The IT Manager can on an assigned case; a severity drop from it is logged as automatic.
        $two = $this->incident(['low', 'high']);
        $this->assign($two);
        $this->triage()->markFalsePositive(Alert::find($this->alertsOf($two)[1]), 'Approved penetration test', $this->nadia);
        $log = $this->caseLog(AuditEvent::CASE_SEVERITY_CHANGED, $two->incidentCase);
        $this->assertTrue($log->properties['automatic']);
        $this->assertSame($this->nadia->id, $log->user_id);
    }

    public function test_resolver_cannot_close_or_return_own_case(): void
    {
        $other = User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create(['name' => 'Second Manager']);
        $incident = DB::transaction(function () {
            $this->incidents()->lockGroup(null);
            $alert = Alert::factory()->create(['client_id' => null, 'severity' => 'high']);

            return $this->incidents()->open(RuleCode::R1, 'Internal', null, collect([$alert]));
        });
        $case = $incident->incidentCase;
        // Self-assignment stays allowed (small team).
        $this->cases()->assign($case, $this->nadia, $this->nadia);
        $this->cases()->acknowledge($case->fresh(), $this->nadia);
        $this->cases()->resolve($case->fresh(), ['root_cause' => 'x', 'resolution_summary' => 'y', 'lessons_learned' => 'z'], $this->nadia);

        $message = 'The person who resolved a case cannot also approve it. Ask another IT Manager or the Super Admin.';
        $this->refused(fn () => $this->cases()->close($case->fresh(), $this->nadia), $message);
        $this->refused(fn () => $this->cases()->returnToAnalyst($case->fresh(), 'Check again', $this->nadia), $message);
        $this->actingAs($this->nadia)->post(route('cases.close', $case->id))->assertSessionHasErrors();
        $this->assertSame(CaseStatus::Resolved, $case->fresh()->status);
        $this->assertSame(0, ActivityLog::whereIn('event', [AuditEvent::CASE_CLOSED, AuditEvent::CASE_RETURNED])->count());

        $this->cases()->close($case->fresh(), $other);
        $this->assertSame(CaseStatus::Closed, $case->fresh()->status);
    }

    public function test_automatic_severity_change_locks_the_case_and_resets_stale_flags(): void
    {
        $incident = $this->incident(['low', 'high']);
        $case = $incident->incidentCase;
        DB::table('cases')->where('id', $case->id)->update(['ack_flag' => TargetFlag::Near->value]);
        $dueBefore = $case->fresh()->ack_due_at;

        DB::enableQueryLog();
        $this->triage()->markFalsePositive(Alert::find($this->alertsOf($incident)[1]), 'Approved penetration test', $this->farah);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertTrue($queries->contains(fn (string $q) => str_contains($q, 'from `cases`') && str_contains($q, 'for update')), 'The case row must be read with FOR UPDATE.');
        $case->refresh();
        $this->assertNotEquals($dueBefore, $case->ack_due_at);
        $this->assertSame(TargetFlag::None, $case->ack_flag);
    }

    public function test_private_disk_is_not_served_over_http(): void
    {
        $storageRoutes = collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn (string $name) => str_starts_with($name, 'storage.'));
        $this->assertSame([], $storageRoutes->values()->all());

        Storage::disk('local')->put('evidence/999/probe.txt', 'secret');
        try {
            $this->get('/storage/evidence/999/probe.txt')->assertNotFound();
            $this->actingAs($this->nadia)->get('/storage/evidence/999/probe.txt')->assertNotFound();
        } finally {
            Storage::disk('local')->deleteDirectory('evidence/999');
        }
    }

    public function test_tampered_evidence_is_not_downloaded(): void
    {
        Storage::fake('local');
        $incident = $this->incident(['high']);
        $this->acknowledge($incident);
        $case = $incident->incidentCase;
        $this->actingAs($this->aiman)->post(route('cases.evidence.store', $case->id), [
            'file' => UploadedFile::fake()->createWithContent('auth.log', "2026-11-10 14:01 failed login from 203.0.113.9\n"),
        ])->assertRedirect();
        $evidence = CaseEvidence::sole();

        // Same size, different bytes: only the hash can tell.
        Storage::disk('local')->put($evidence->stored_path, "2026-11-10 14:01 failed login from 203.0.113.8\n");
        $response = $this->get(route('cases.evidence.download', [$case->id, $evidence->id]));
        $response->assertStatus(500);
        $this->assertStringNotContainsString('203.0.113.8', (string) $response->getContent());
        $this->assertStringNotContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $log = ActivityLog::where('event', AuditEvent::EVIDENCE_INTEGRITY_FAILED)->sole();
        $this->assertSame($case->id, $log->subject_id);
        $this->assertSame($evidence->id, $log->properties['evidence_id']);
        $this->assertSame($evidence->sha256, $log->properties['expected_sha256']);
        $this->assertSame(hash('sha256', "2026-11-10 14:01 failed login from 203.0.113.8\n"), $log->properties['actual_sha256']);
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::AUDIT_EXPORTED)->count());

        // A different size is refused as well.
        Storage::disk('local')->put($evidence->stored_path, 'short');
        $this->get(route('cases.evidence.download', [$case->id, $evidence->id]))->assertStatus(500);
        $this->assertSame(2, ActivityLog::where('event', AuditEvent::EVIDENCE_INTEGRITY_FAILED)->count());
    }

    /** An open incident of Client A with its case (opened through the real service) and one alert per severity. */
    private function incident(array $severities): Incident
    {
        return DB::transaction(function () use ($severities) {
            $this->incidents()->lockGroup($this->client->id);
            $alerts = collect($severities)->map(fn (string $s, int $i) => Alert::factory()->forClient($this->client)->create([
                'severity' => $s,
                'source_ip' => '198.51.100.7',
                'detected_at' => now()->subMinutes(30 - $i),
            ]));

            return $this->incidents()->open(RuleCode::R1, 'Same source IP 198.51.100.7', $this->client->id, $alerts);
        });
    }

    /** @return list<int> linked alert ids in detection order */
    private function alertsOf(Incident $incident): array
    {
        return Alert::where('incident_id', $incident->id)->where('status', 'linked')->orderBy('detected_at')->pluck('id')->all();
    }

    private function assign(Incident $incident): void
    {
        $this->cases()->assign($incident->incidentCase->fresh(), $this->aiman, $this->nadia);
    }

    private function acknowledge(Incident $incident): void
    {
        $this->assign($incident);
        $this->cases()->acknowledge($incident->incidentCase->fresh(), $this->aiman);
    }

    private function resolve(Incident $incident): void
    {
        $this->acknowledge($incident);
        $this->cases()->resolve($incident->incidentCase->fresh(), ['root_cause' => 'x', 'resolution_summary' => 'y', 'lessons_learned' => 'z'], $this->aiman);
    }

    private function caseLog(string $event, IncidentCase $case): ActivityLog
    {
        return ActivityLog::where('event', $event)->where('subject_type', $case->getMorphClass())->where('subject_id', $case->id)->latest('id')->firstOrFail();
    }

    private function refused(Closure $change, string $message): void
    {
        try {
            $change();
            $this->fail("Expected a refusal containing \"{$message}\".");
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, collect($e->errors())->flatten()->join(' '));
        }
    }

    private function incidents(): IncidentService
    {
        return app(IncidentService::class);
    }

    private function cases(): CaseService
    {
        return app(CaseService::class);
    }

    private function triage(): TriageService
    {
        return app(TriageService::class);
    }
}
