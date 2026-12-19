<?php

namespace Tests\Feature\Cases;

use App\Enums\AlertSeverity;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\CaseService;
use App\Services\IncidentService;
use App\Support\AuditEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Auditor's read-only views (Table 3.2, FR-10): the case audit trail tab on the activity log
 * (wireframe 15) and Closed Cases with a formula-safe, logged extract (wireframe 21).
 */
class AuditorCasesTest extends TestCase
{
    private Client $clientA;

    private Client $clientB;

    private User $nadia;

    private User $aiman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-10 14:00', 'Asia/Kuala_Lumpur')); // a Tuesday
        $this->clientA = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->clientB = Client::factory()->create(['code' => 'CLB', 'name' => 'Client B']);
        $this->nadia = User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create(['name' => 'Nadia K.']);
        $this->aiman = User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA, $this->clientB)->twoFactorConfirmed()->create(['name' => 'Aiman R.']);
    }

    public function test_auditor_sees_closed_cases_only_read_only(): void
    {
        $old = $this->closedCase($this->clientA, AlertSeverity::Low, 'Port scan from external IP');
        $this->travel(100)->days();
        $closed = $this->closedCase($this->clientB, AlertSeverity::Medium, 'Repeated failed logins on HR portal');
        $resolved = $this->resolvedCase($this->clientA, AlertSeverity::High, 'Malware on finance workstation');
        $open = $this->openCase($this->clientA, AlertSeverity::Critical, 'Ransomware note on file server');

        $this->actingAsRole(Role::Auditor);
        $this->get(route('cases.closed'))->assertOk()
            ->assertSee('Read-only view.')
            ->assertSee($closed->reference())
            ->assertSee('Repeated failed logins on HR portal')
            ->assertSee('Nadia K.')
            ->assertSee('Both met')
            ->assertDontSee($old->reference())       // closed over 90 days ago
            ->assertDontSee($resolved->reference())
            ->assertDontSee($open->reference());

        $this->get(route('cases.closed', ['closed' => 'all']))->assertOk()->assertSee($old->reference());
        $this->get(route('cases.closed', ['closed' => 'all', 'severity' => 'low']))->assertOk()
            ->assertSee($old->reference())->assertDontSee($closed->reference());
        $this->get(route('cases.closed', ['closed' => 'all', 'client_id' => $this->clientB->id]))->assertOk()
            ->assertSee($closed->reference())->assertDontSee($old->reference());
        $this->get(route('cases.closed', ['closed' => 'all', 'target' => 'breached']))->assertOk()
            ->assertSee('No closed cases match these filters.');
        $this->get(route('cases.closed', ['closed' => 'all', 'q' => 'HR portal']))->assertOk()
            ->assertSee($closed->reference())->assertDontSee($old->reference());
        $this->get(route('cases.closed', ['severity' => 'urgent']))->assertRedirect(route('cases.closed'));

        // The detail panel: timeline, resolution, client data and the case's own audit trail.
        $page = $this->get(route('cases.closed', ['case' => $closed->id]))->assertOk()
            ->assertSee($closed->reference().' · Repeated failed logins on HR portal')
            ->assertSee('Resolution accepted; status Resolved → Closed')
            ->assertSee('Password spraying from a single external IP')
            ->assertSee('Source IP blocked, affected accounts reset')
            ->assertSee('Add rate limiting on the HR portal login')
            ->assertSee('Client data involved')
            ->assertSee('CASE_CLOSED')
            ->assertSee('status: resolved → closed')
            ->assertSee('Export extract (CSV)')
            ->assertSee(route('cases.closed.export', ['case' => $closed->id]), false);

        // No change controls of any kind for this page.
        foreach (['cases.reopen', 'cases.close', 'cases.return', 'cases.assign', 'cases.severity', 'cases.notes.store', 'cases.evidence.store', 'cases.client-notified'] as $route) {
            $page->assertDontSee(route($route, $closed->id), false);
        }
        $page->assertDontSee('Reopen case')->assertDontSee('Add note');

        // Only closed cases can be selected, with the same 403 for every refusal.
        $forbidden = $this->get(route('cases.closed', ['case' => $resolved->id]))->assertForbidden()->getContent();
        $this->assertSame($forbidden, $this->get(route('cases.closed', ['case' => 999999]))->assertForbidden()->getContent());
        $this->assertSame($forbidden, $this->get(route('cases.closed', ['case' => '1 or 1=1']))->assertForbidden()->getContent());

        // The Auditor still cannot open the working case page.
        $this->get(route('cases.show', $closed->id))->assertForbidden();
    }

    public function test_case_trail_tab_lists_case_events(): void
    {
        $first = $this->closedCase($this->clientA, AlertSeverity::High, 'Brute force on VPN');
        $second = $this->openCase($this->clientB, AlertSeverity::Critical, 'Ransomware note on file server');
        app(CaseService::class)->assign($second, $this->aiman, $this->nadia);
        $this->travel(20)->minutes();
        $this->artisan('soc:check-targets')->assertSuccessful(); // TARGET_BREACH on the second case
        app(ActivityLogger::class)->log(AuditEvent::USER_CREATED, $this->aiman, ['email' => 'someone@demo.test'], $this->nadia);

        $this->actingAsRole(Role::Auditor);
        $this->get(route('audit.index'))->assertOk()->assertSee(route('audit.cases'), false)->assertDontSee('Arrives with incident cases');

        // Rows are matched by their event badge (the event filter lists every code as an option).
        $row = fn (string $event) => 'font-monospace">'.$event.'</span>';
        $this->get(route('audit.cases'))->assertOk()
            ->assertSee('Case audit trail')
            ->assertSee($row('CASE_ASSIGN'), false)
            ->assertSee($row('CASE_ACKNOWLEDGED'), false)
            ->assertSee($row('CASE_CLOSED'), false)
            ->assertSee($row('INCIDENT_CREATED'), false)
            ->assertSee($row('TARGET_BREACH'), false)
            ->assertSee('assigned to: — → Aiman R.')
            ->assertSee($first->reference())
            ->assertSee($second->reference())
            ->assertDontSee('USER_CREATED')
            ->assertDontSee('someone@demo.test');

        $this->get(route('audit.cases', ['case' => $first->reference()]))->assertOk()
            ->assertSee($row('CASE_CLOSED'), false)->assertSee($row('INCIDENT_CREATED'), false)
            ->assertDontSee($row('TARGET_BREACH'), false)->assertDontSee($second->reference());
        $this->get(route('audit.cases', ['case' => (string) $second->id]))->assertOk()
            ->assertSee($row('TARGET_BREACH'), false)->assertDontSee($row('CASE_CLOSED'), false);
        $this->get(route('audit.cases', ['client_id' => $this->clientB->id]))->assertOk()
            ->assertSee($second->reference())->assertDontSee($row('CASE_CLOSED'), false);
        $this->get(route('audit.cases', ['from' => '2026-11-11']))->assertOk()->assertSee('No case events match these filters.');
        $this->get(route('audit.cases', ['case' => "1'; drop table cases"]))->assertRedirect(route('audit.cases'))->assertSessionHasErrors('case');

        $this->actingAsRole(Role::SuperAdmin);
        $this->get(route('audit.cases'))->assertOk()->assertSee($row('CASE_CLOSED'), false);

        foreach ([Role::ItManager, Role::SocAnalyst, Role::ClientViewer] as $role) {
            $this->actingAsRole($role, [$this->clientA]);
            $this->get(route('audit.cases'))->assertForbidden();
        }
    }

    public function test_extract_is_formula_safe_and_logged(): void
    {
        $hostile = User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA)->twoFactorConfirmed()
            ->create(['name' => '=HYPERLINK("http://example.test")']);
        $case = $this->closedCase($this->clientA, AlertSeverity::High, 'Brute force on VPN', $hostile);
        $rowsOf = fn (Model $subject) => ActivityLog::where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())->count();
        $this->assertGreaterThan(0, $rowsOf($case->incident)); // split and merge reasons are logged on the incident
        $expected = $rowsOf($case) + $rowsOf($case->incident);

        $auditor = $this->actingAsRole(Role::Auditor);
        $response = $this->get(route('cases.closed.export', ['case' => $case->id]))->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $csv = $response->streamedContent();

        $this->assertStringContainsString('"\'=HYPERLINK(', $csv);
        $this->assertStringNotContainsString(',"=HYPERLINK(', $csv);
        $this->assertStringNotContainsString(',=HYPERLINK(', $csv);
        $this->assertStringContainsString('CASE_CLOSED', $csv);

        $lines = array_filter(explode("\n", trim($csv)));
        $log = ActivityLog::where('event', AuditEvent::AUDIT_EXPORTED)->sole();
        $this->assertSame($auditor->id, $log->user_id);
        $this->assertSame($case->getMorphClass(), $log->subject_type);
        $this->assertSame($case->id, $log->subject_id);
        $this->assertSame($this->clientA->id, $log->client_id);
        $this->assertSame('case_audit_trail', $log->properties['type']);
        $this->assertSame($case->reference(), $log->properties['case']);
        $this->assertSame($expected, $log->properties['row_count']);
        $this->assertCount($expected + 1, $lines); // header + the rows that existed when it was asked for
        $this->assertStringNotContainsString(',EXPORT,', $csv); // its own log row came after the freeze

        // Only a selected closed case, and only with audit.export.
        $open = $this->openCase($this->clientA, AlertSeverity::Low, 'Port scan');
        $this->get(route('cases.closed.export', ['case' => $open->id]))->assertForbidden();
        $this->get(route('cases.closed.export'))->assertForbidden();
        $this->assertSame(1, ActivityLog::where('event', AuditEvent::AUDIT_EXPORTED)->count());
    }

    public function test_other_roles_cannot_open_closed_cases_page(): void
    {
        $case = $this->closedCase($this->clientA, AlertSeverity::High, 'Brute force on VPN');

        foreach ([Role::ItManager, Role::SocAnalyst, Role::ClientViewer] as $role) {
            $this->actingAsRole($role, [$this->clientA]);
            $this->get(route('cases.closed'))->assertForbidden();
            $this->get(route('cases.closed.export', ['case' => $case->id]))->assertForbidden();
        }

        $this->actingAsRole(Role::SuperAdmin);
        $this->get(route('cases.closed', ['case' => $case->id]))->assertOk()->assertSee($case->reference())->assertDontSee('Reopen case');
        $this->get(route('cases.closed.export', ['case' => $case->id]))->assertOk();

        $this->actingAsRole(Role::Auditor);
        $this->get(route('audit.index'))->assertOk()
            ->assertSee(route('cases.closed'), false)
            ->assertSee(route('audit.cases'), false);
    }

    private function openCase(Client $client, AlertSeverity $severity, string $title): IncidentCase
    {
        $service = app(IncidentService::class);

        return DB::transaction(function () use ($service, $client, $severity, $title) {
            $service->lockGroup($client->id);
            $alert = Alert::factory()->forClient($client)->create(['severity' => $severity, 'asset' => 'srv-01']);

            return $service->open(RuleCode::R1, $title, $client->id, collect([$alert]))->incidentCase;
        })->fresh();
    }

    private function resolvedCase(Client $client, AlertSeverity $severity, string $title, ?User $analyst = null): IncidentCase
    {
        $analyst ??= $this->aiman;
        $service = app(CaseService::class);
        $case = $service->assign($this->openCase($client, $severity, $title), $analyst, $this->nadia);
        $this->travel(5)->minutes();
        $case = $service->acknowledge($case->fresh(), $analyst);

        return $service->resolve($case->fresh(), [
            'root_cause' => 'Password spraying from a single external IP',
            'resolution_summary' => 'Source IP blocked, affected accounts reset',
            'lessons_learned' => 'Add rate limiting on the HR portal login',
        ], $analyst)->fresh();
    }

    private function closedCase(Client $client, AlertSeverity $severity, string $title, ?User $analyst = null): IncidentCase
    {
        return app(CaseService::class)->close($this->resolvedCase($client, $severity, $title, $analyst), $this->nadia)->fresh();
    }
}
