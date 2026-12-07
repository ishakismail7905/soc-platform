<?php

namespace Tests\Feature\Portal;

use App\Enums\AlertEventType;
use App\Enums\AlertSeverity;
use App\Enums\CaseNoteKind;
use App\Enums\CaseStatus;
use App\Enums\ReportType;
use App\Enums\Role;
use App\Enums\TargetFlag;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\CaseComment;
use App\Models\CaseEvidence;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\CaseService;
use App\Services\ReportService;
use App\Support\PortalCase;
use App\Support\ReportPeriod;
use App\Support\ReportSpec;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ReadsPdf;
use Tests\TestCase;

/**
 * The sanitised client portal (wireframe 17, FR-14, Plan 5 Task 3). A Client Viewer sees an
 * allow-list of fields about their own client's cases, and nothing else.
 */
class ClientPortalTest extends TestCase
{
    use ReadsPdf;

    private Client $clientA;

    private Client $clientB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-08 14:52', 'Asia/Kuala_Lumpur'));
        $this->clientA = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->clientB = Client::factory()->create(['code' => 'CLB', 'name' => 'Client B ZQOTHERCLIENT']);
    }

    /** Review Focus 1: every portal page, the monthly report's preview and HTML, and the text inside the PDF. */
    public function test_portal_and_monthly_pdf_show_only_allow_listed_fields(): void
    {
        Storage::fake('local');
        Settings::set('portal.comments_enabled', true, $this->superAdmin());
        $analyst = $this->analyst('ZQANALYST R.');
        $manager = User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create(['name' => 'ZQMANAGER K.']);
        $case = $this->makeCase($this->clientA, [
            'title' => 'ZQTITLE logins from 203.0.113.77 at Client B ZQOTHERCLIENT', 'assigned_to' => $analyst->id,
        ]);
        Alert::factory()->forClient($this->clientA)->create([
            'incident_id' => $case->incident_id, 'status' => 'linked', 'event_type' => AlertEventType::AuthFailure,
            'title' => 'ZQALERT', 'description' => 'ZQDESCRIPTION', 'asset' => 'ZQASSET-01', 'username' => 'zquser',
            'source_ip' => '203.0.113.77', 'destination_ip' => '192.0.2.88', 'source_tool' => 'ZQTOOL', 'raw_payload' => 'ZQRAWLOG',
        ]);
        $this->makeCase($this->clientB, ['title' => 'ZQFOREIGN', 'client_summary' => 'ZQFOREIGNSUMMARY']);

        $service = app(CaseService::class);
        $service->acknowledge($case, $analyst);
        $service->addNote($case, CaseNoteKind::Note, 'ZQNOTE', $analyst);
        (new CaseEvidence)->forceFill([
            'case_id' => $case->id, 'user_id' => $analyst->id, 'original_name' => 'ZQEVIDENCE.log',
            'stored_path' => 'evidence/zqpath', 'mime' => 'text/plain', 'size' => 10, 'sha256' => str_repeat('b', 64),
        ])->save();
        $resolution = ['root_cause' => 'ZQROOTCAUSE', 'resolution_summary' => 'Account secured and source blocked', 'lessons_learned' => 'ZQLESSONS'];
        $service->resolve($case, $resolution, $analyst);
        $service->returnToAnalyst($case, 'ZQRETURN', $manager);

        $viewer = $this->viewer($this->clientA);
        // While it is back with the analyst, the earlier resolution text is not shown.
        $this->actingAs($viewer);
        $this->assertClean($this->get(route('dashboard', ['case' => $case->id]))->assertOk()
            ->assertDontSee('Account secured and source blocked'));

        $service->resolve($case, $resolution, $analyst);
        $service->changeSeverity($case, AlertSeverity::High, 'ZQREASON', $manager);
        $service->close($case, $manager);

        $this->assertClean($this->get(route('dashboard'))->assertOk()
            ->assertSee($case->reference())->assertSee('Suspicious login activity detected'));
        $panel = $this->get(route('dashboard', ['case' => $case->id]))->assertOk()
            ->assertSee('Account secured and source blocked');
        $this->assertClean($panel);
        $this->assertClean($this->get(route('portal.reports'))->assertOk());

        // The view holds PortalCase objects, never the model, and their fields are this list exactly.
        $this->assertInstanceOf(PortalCase::class, $panel->viewData('selected'));
        $this->assertContainsOnlyInstancesOf(PortalCase::class, $panel->viewData('cases')->items());
        $this->assertSame(
            ['id', 'reference', 'summary', 'severity', 'status', 'openedAt', 'lastUpdateAt', 'resolutionSummary', 'timeline'],
            array_keys(get_object_vars($panel->viewData('selected')))
        );

        foreach ([route('cases.show', $case->id), route('cases.index'), route('alerts.index'), route('incidents.show', $case->incident_id)] as $url) {
            $this->assertClean($this->get($url)->assertForbidden());
        }

        // The monthly client report, made once November is over: its data, its HTML and the PDF itself.
        $this->travelTo(Carbon::parse('2026-12-01 07:00', 'Asia/Kuala_Lumpur'));
        $spec = ReportSpec::monthlyClient($this->clientA, ReportPeriod::containing(ReportType::MonthlyClient, Carbon::parse('2026-11-01')));
        $reports = app(ReportService::class);
        $data = $reports->contents($spec)['data'];
        $this->assertContainsOnlyInstancesOf(PortalCase::class, $data['cases']);
        array_walk_recursive($data, fn ($value) => $this->assertNotInstanceOf(Model::class, $value));
        $html = $reports->html($spec);
        $this->assertStringContainsString('Suspicious login activity detected', $html);
        $this->assertCleanText($html);

        $report = $reports->generate($spec, $manager);
        $pdf = $this->actingAs($viewer)->get(route('portal.reports.download', $report->id))->assertOk()->streamedContent();
        $text = $this->pdfText($pdf);
        // The text really was read: what should be there is there.
        $flat = preg_replace('/\s+/', '', $text);
        foreach (['Client A', 'November 2026', $case->reference(), 'Suspicious login activity detected', 'Account secured and source blocked'] as $expected) {
            $this->assertStringContainsString(str_replace(' ', '', $expected), $flat);
        }
        $this->assertCleanText($text);
        $this->assertCleanText($flat); // a marker broken over two lines
        $this->assertClean($this->get(route('portal.reports'))->assertOk()->assertSee('November 2026'));
        $this->assertClean($this->get(route('dashboard'))->assertOk()->assertSee('November 2026'));
    }

    public function test_viewer_sees_only_own_client(): void
    {
        $mine = $this->makeCase($this->clientA, ['client_summary' => 'Mine to see']);
        $foreign = $this->makeCase($this->clientB);
        $merged = $this->makeCase($this->clientA, ['status' => CaseStatus::Merged]);
        $dismissed = $this->makeCase($this->clientA, ['status' => CaseStatus::Dismissed]);
        $internal = IncidentCase::factory()->forIncident(Incident::factory()->create(['client_id' => null]))->create();

        $this->actingAs($this->viewer($this->clientA));
        $page = $this->get(route('dashboard'))->assertOk()->assertViewIs('dashboard.client')
            ->assertSee('Client A · Security Summary')
            ->assertSee('Incidents affecting Client A')
            ->assertSee('Mine to see');
        $this->assertSame([$mine->id], array_column($page->viewData('cases')->items(), 'id'));

        $missing = $this->get(route('dashboard', ['case' => 999999]))->assertForbidden()->getContent();
        foreach ([$foreign->id, $merged->id, $dismissed->id, $internal->id, 'abc', '-1', [$mine->id]] as $case) {
            $this->assertSame($missing, $this->get(route('dashboard', ['case' => $case]))->assertForbidden()->getContent());
        }

        // A viewer whose client link was removed sees nothing (fail closed).
        $this->actingAsRole(Role::ClientViewer);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Mine to see');
        $this->get(route('dashboard', ['case' => $mine->id]))->assertForbidden();
    }

    public function test_sensitive_view_logged(): void
    {
        $case = $this->makeCase($this->clientA);
        $viewer = $this->viewer($this->clientA);
        $this->actingAs($viewer);

        $this->get(route('dashboard'))->assertOk();
        $this->get(route('dashboard', ['case' => 999999]))->assertForbidden();
        $this->assertSame(0, ActivityLog::where('event', 'SENSITIVE_VIEW')->count());

        $this->get(route('dashboard', ['case' => $case->id]))->assertOk();
        $log = ActivityLog::where('event', 'SENSITIVE_VIEW')->sole();
        $this->assertSame($viewer->id, $log->user_id);
        $this->assertSame($this->clientA->id, $log->client_id);
        $this->assertSame($case->id, $log->subject_id);
        $this->assertSame($case->reference(), $log->properties['case']);
        $this->artisan('soc:audit-verify')->assertSuccessful();

        // On the case's audit trail for staff, but not in the investigation timeline.
        $this->actingAs($this->manager());
        $this->get(route('cases.show', [$case->id, 'tab' => 'audit']))->assertSee('SENSITIVE_VIEW');
        $this->get(route('cases.show', $case->id))->assertDontSee('Sensitive view');
    }

    public function test_tiles(): void
    {
        $viewer = $this->viewer($this->clientA);
        $this->actingAs($viewer);
        $this->get(route('dashboard'))->assertSeeInOrder(['Open incidents', '0', 'Resolved this month', '0', 'Response targets met', '—', 'this month']);

        $met = ['ack_flag' => TargetFlag::Met, 'resolve_flag' => TargetFlag::Met];
        $this->makeCase($this->clientA);
        $this->makeCase($this->clientA, ['status' => CaseStatus::InProgress]);
        $this->makeCase($this->clientA, ['status' => CaseStatus::Merged]);
        $monthStart = Carbon::parse('2026-11-01 00:00', 'Asia/Kuala_Lumpur');
        $this->makeCase($this->clientA, ['status' => CaseStatus::Resolved, 'resolved_at' => $monthStart] + $met);
        $this->makeCase($this->clientA, ['status' => CaseStatus::Closed, 'resolved_at' => now()->subDay()] + $met);
        // Acknowledged late: one of the two targets missed, so not met.
        $this->makeCase($this->clientA, ['status' => CaseStatus::Closed, 'resolved_at' => now()->subDay(), 'ack_flag' => TargetFlag::Breached, 'resolve_flag' => TargetFlag::Met]);
        // Resolved, but never had targets: counted as resolved, left out of the percentage.
        $this->makeCase($this->clientA, ['status' => CaseStatus::Closed, 'resolved_at' => now()->subDay()]);
        // Last month (MYT), a dismissed case and another client: not counted.
        $this->makeCase($this->clientA, ['status' => CaseStatus::Closed, 'resolved_at' => $monthStart->copy()->subSecond()] + $met);
        $this->makeCase($this->clientA, ['status' => CaseStatus::Dismissed, 'resolved_at' => now()->subDay()] + $met);
        $this->makeCase($this->clientB, ['status' => CaseStatus::Resolved, 'resolved_at' => now()->subDay()] + $met);

        $page = $this->get(route('dashboard'))->assertOk()
            ->assertSeeInOrder(['Open incidents', '2', 'Resolved this month', '4', 'Response targets met', '67%', 'this month']);
        $this->assertSame(['open' => 2, 'resolved' => 4, 'targetsMet' => 67], $page->viewData('tiles'));
    }

    public function test_timeline_has_neutral_labels_and_times_only(): void
    {
        $analyst = $this->analyst('Aiman R.');
        $manager = $this->manager();
        $case = $this->makeCase($this->clientA, ['assigned_to' => $analyst->id, 'opened_at' => now()]);
        $service = app(CaseService::class);
        $resolution = ['root_cause' => 'x', 'resolution_summary' => 'Port closed', 'lessons_learned' => 'x'];

        $this->travel(10)->minutes();
        $service->acknowledge($case, $analyst);
        $this->travel(10)->minutes();
        $service->resolve($case, $resolution, $analyst);
        $this->travel(10)->minutes();
        $service->close($case, $manager);
        $this->travel(10)->minutes();
        $service->reopen($case, $manager);
        $this->travel(10)->minutes();
        $service->changeSeverity($case, AlertSeverity::Critical, 'not a status change', $manager);

        $this->actingAs($this->viewer($this->clientA));
        $selected = $this->get(route('dashboard', ['case' => $case->id]))->assertOk()
            ->assertSeeInOrder(['08 Nov 15:32', 'Reopened', '08 Nov 15:22', 'Closed', '08 Nov 15:12', 'Resolved', '08 Nov 15:02', 'Investigation started', '08 Nov 14:52', 'Incident opened'])
            ->assertDontSee('Port closed') // reopened: the old resolution no longer applies
            ->viewData('selected');

        $this->assertSame(['Reopened', 'Closed', 'Resolved', 'Investigation started', 'Incident opened'], array_column($selected->timeline, 'label'));
        $this->assertSame(['at', 'label'], array_keys($selected->timeline[0]));
        $this->assertSame('15:32', $selected->lastUpdateAt->format('H:i'));
    }

    public function test_default_summary_follows_the_dominant_event_type(): void
    {
        $expected = [
            'auth_failure' => 'Suspicious login activity detected',
            'auth_success' => 'Suspicious login activity detected',
            'malware' => 'Malware detected on a system',
            'web_attack' => 'Attack attempt against a web application',
            'port_scan' => 'Network scanning detected',
            'availability' => 'Service availability issue',
            'firewall_block' => 'Blocked suspicious connection',
            'policy_violation' => 'Security policy violation',
            'account_lockout' => 'Security event under review',
            'other' => 'Security event under review',
        ];
        $this->assertEqualsCanonicalizing(array_column(AlertEventType::cases(), 'value'), array_keys($expected));
        $want = [];
        foreach ($expected as $type => $text) {
            $case = $this->makeCase($this->clientA);
            $this->link($case, $type, 2);
            $this->link($case, $type === 'other' ? 'malware' : 'other', 1);
            $want[$case->id] = $text;
        }
        $empty = $this->makeCase($this->clientA);
        $want[$empty->id] = 'Security event under review';

        $this->actingAs($this->viewer($this->clientA));
        $page = $this->get(route('dashboard'))->assertOk();
        $this->assertEquals($want, array_column($page->viewData('cases')->items(), 'summary', 'id'));
    }

    public function test_staff_edit_the_client_summary(): void
    {
        $analyst = $this->analyst('Aiman R.');
        $case = $this->makeCase($this->clientA, ['assigned_to' => $analyst->id]);
        $this->link($case, 'port_scan', 1);
        $url = route('cases.client-summary', $case->id);

        $this->actingAs($analyst);
        $this->get(route('cases.show', $case->id))->assertOk()
            ->assertSee('Client summary')->assertSee('Network scanning detected')->assertSee('action="'.$url.'"', false);
        $this->post($url, ['client_summary' => str_repeat('a', 301)])->assertSessionHasErrors('client_summary');
        $this->post($url, ['client_summary' => 'Scan of your <b>public</b> website'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Scan of your <b>public</b> website', $case->fresh()->client_summary);

        $log = ActivityLog::where('event', 'CASE_CLIENT_SUMMARY_CHANGED')->sole();
        $this->assertSame(['from' => null, 'to' => 'Scan of your <b>public</b> website'], $log->properties['client_summary']);
        $this->assertSame($analyst->id, $log->user_id);

        // The same text again changes and logs nothing.
        $this->post($url, ['client_summary' => 'Scan of your <b>public</b> website'])->assertSessionHasErrors('client_summary');
        $this->assertSame(1, ActivityLog::where('event', 'CASE_CLIENT_SUMMARY_CHANGED')->count());

        $this->actingAs($this->viewer($this->clientA));
        $this->get(route('dashboard'))->assertSee('Scan of your <b>public</b> website')->assertDontSee('<b>public</b>', false);
        $this->post($url, ['client_summary' => 'x'])->assertForbidden();

        // Another analyst of the same client sees it but cannot change it.
        $this->actingAs($this->analyst('Farah N.'));
        $this->get(route('cases.show', $case->id))->assertOk()->assertDontSee('action="'.$url.'"', false);
        $this->post($url, ['client_summary' => 'x'])->assertForbidden();

        // The IT Manager may clear it, which brings the neutral default back.
        $this->actingAs($this->manager());
        $this->post($url, ['client_summary' => ''])->assertSessionHasNoErrors();
        $this->assertNull($case->fresh()->client_summary);

        // A case the client never sees has no client summary to write.
        $merged = $this->makeCase($this->clientA, ['status' => CaseStatus::Merged]);
        $this->post(route('cases.client-summary', $merged->id), ['client_summary' => 'x'])->assertSessionHasErrors('client_summary');
        $this->assertNull($merged->fresh()->client_summary);
    }

    public function test_comments_only_when_enabled_and_logged(): void
    {
        $case = $this->makeCase($this->clientA);
        $foreign = $this->makeCase($this->clientB);
        $merged = $this->makeCase($this->clientA, ['status' => CaseStatus::Merged]);
        $viewer = $this->viewer($this->clientA);
        $url = route('portal.comments.store', $case->id);

        // Off by default: no form, and a direct POST is refused.
        $this->actingAs($viewer);
        $this->get(route('dashboard', ['case' => $case->id]))->assertOk()->assertDontSee('Add a comment')->assertDontSee($url);
        $this->post($url, ['body' => 'Hello'])->assertForbidden();
        $this->assertSame(0, CaseComment::count());

        Settings::set('portal.comments_enabled', true, $this->superAdmin());
        $this->get(route('dashboard', ['case' => $case->id]))->assertOk()->assertSee('Add a comment')->assertSee($url);
        $this->post($url, ['body' => ''])->assertSessionHasErrors('body');
        $this->post($url, ['body' => str_repeat('a', 2001)])->assertSessionHasErrors('body');
        foreach ([$foreign->id, $merged->id, 999999, 'abc'] as $id) {
            $this->post(route('portal.comments.store', $id), ['body' => 'Hello'])->assertForbidden();
        }
        $this->assertSame(0, CaseComment::count());

        $this->post($url, ['body' => 'Was <script>alert(1)</script> our VPN?'])->assertRedirect(route('dashboard', ['case' => $case->id]));
        $comment = CaseComment::sole();
        $this->assertSame([$case->id, $viewer->id], [$comment->case_id, $comment->user_id]);
        $log = ActivityLog::where('event', 'CASE_CLIENT_COMMENT')->sole();
        $this->assertSame([$viewer->id, $case->id, $this->clientA->id], [$log->user_id, $log->subject_id, $log->client_id]);
        $this->assertSame($comment->id, $log->properties['comment_id']);
        $this->assertStringNotContainsString('VPN', $log->getRawOriginal('properties'));

        // Escaped, for the client's viewers and for staff; not for another client.
        $escaped = 'Was &lt;script&gt;alert(1)&lt;/script&gt; our VPN?';
        $this->get(route('dashboard', ['case' => $case->id]))->assertSee($escaped, false);
        $this->actingAs($this->viewer($this->clientA));
        $this->get(route('dashboard', ['case' => $case->id]))->assertSee($escaped, false)->assertDontSee($viewer->name);
        $this->actingAs($this->viewer($this->clientB));
        $this->get(route('dashboard', ['case' => $foreign->id]))->assertOk()->assertDontSee('our VPN');
        $this->actingAs($this->manager());
        $this->get(route('cases.show', $case->id))->assertSee('Client comments')->assertSee($escaped, false)->assertSee($viewer->name);
        $this->post($url, ['body' => 'staff'])->assertForbidden();

        // Switched off again: read-only.
        Settings::set('portal.comments_enabled', false, $this->superAdmin());
        $this->actingAs($viewer);
        $this->get(route('dashboard', ['case' => $case->id]))->assertSee($escaped, false)->assertDontSee('Add a comment');
        $this->post($url, ['body' => 'Hello'])->assertForbidden();
    }

    public function test_comments_are_rate_limited_per_viewer(): void
    {
        Settings::set('portal.comments_enabled', true, $this->superAdmin());
        $case = $this->makeCase($this->clientA);
        $this->actingAs($this->viewer($this->clientA));
        for ($i = 0; $i < 10; $i++) {
            $this->post(route('portal.comments.store', $case->id), ['body' => "Comment {$i}"])->assertRedirect();
        }
        $this->post(route('portal.comments.store', $case->id), ['body' => 'One too many'])->assertTooManyRequests();
        $this->assertSame(10, CaseComment::count());

        $this->actingAs($this->viewer($this->clientA));
        $this->post(route('portal.comments.store', $case->id), ['body' => 'Someone else'])->assertRedirect();
    }

    public function test_comments_are_append_only(): void
    {
        $comment = new CaseComment(['body' => 'Original']);
        $comment->forceFill(['case_id' => $this->makeCase($this->clientA)->id, 'user_id' => $this->viewer($this->clientA)->id])->save();

        foreach ([fn () => $comment->update(['body' => 'edited']), fn () => $comment->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('The model allowed a change');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
        foreach ([fn () => DB::table('case_comments')->update(['body' => 'edited']), fn () => DB::table('case_comments')->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('The database allowed a change');
            } catch (QueryException $e) {
                $this->assertStringContainsString('case_comments is append-only', $e->getMessage());
            }
        }
        $this->assertSame('Original', CaseComment::sole()->body);
    }

    public function test_super_admin_switches_comments(): void
    {
        $this->assertFalse(Settings::get('portal.comments_enabled'));
        $admin = $this->superAdmin();
        $this->actingAs($admin);
        $this->get(route('settings.edit'))->assertOk()->assertSee('Client portal')->assertSee('Turn comments on');
        $this->get(route('admin.clients.index'))->assertOk()->assertDontSee('Turn comments on');
        $reason = ['reason' => 'Agreed with the client'];
        $this->put(route('settings.portal'), ['comments_enabled' => 'maybe', ...$reason])->assertSessionHasErrorsIn('portal', 'comments_enabled');
        $this->put(route('settings.portal'), ['comments_enabled' => '1'])->assertSessionHasErrorsIn('portal', 'reason');
        $this->assertFalse(Settings::get('portal.comments_enabled'));

        $this->put(route('settings.portal'), ['comments_enabled' => '1', ...$reason])->assertRedirect(route('settings.edit'));
        $this->assertTrue(Settings::get('portal.comments_enabled'));
        $this->assertDatabaseHas('settings', ['key' => 'portal.comments_enabled', 'updated_by' => $admin->id]);
        $log = ActivityLog::where('event', 'SETTINGS_UPDATED')->sole();
        $this->assertSame(['field' => 'portal.comments_enabled', 'from' => false, 'reason' => 'Agreed with the client', 'to' => true], $log->properties);
        $this->get(route('settings.edit'))->assertSee('Turn comments off');

        // Sending the same value again is not a change.
        $this->put(route('settings.portal'), ['comments_enabled' => '1', ...$reason]);
        $this->assertSame(1, ActivityLog::where('event', 'SETTINGS_UPDATED')->count());

        foreach ([Role::ItManager, Role::Auditor] as $role) {
            $this->actingAsRole($role);
            $this->put(route('settings.portal'), ['comments_enabled' => '0'])->assertForbidden();
        }
        foreach ([Role::SocAnalyst, Role::ClientViewer] as $role) {
            $this->actingAsRole($role, [$this->clientA]);
            $this->put(route('settings.portal'), ['comments_enabled' => '0'])->assertForbidden();
        }
        $this->assertTrue(Settings::get('portal.comments_enabled'));
    }

    public function test_settings_fall_back_to_safe_defaults(): void
    {
        // A value of the wrong type (edited by hand) never switches anything on.
        DB::table('settings')->insert(['key' => 'portal.comments_enabled', 'value' => '"yes"']);
        $this->assertFalse(Settings::get('portal.comments_enabled'));

        $this->expectException(\InvalidArgumentException::class);
        Settings::get('no.such.setting');
    }

    public function test_monthly_reports_page(): void
    {
        $this->actingAs($this->viewer($this->clientA));
        $html = $this->get(route('portal.reports'))->assertOk()
            ->assertSee('Monthly reports appear here once generated')
            ->getContent();
        $this->assertMatchesRegularExpression('/aria-current="page"[^>]*>\s*Monthly Reports/', $html);

        $this->actingAs($this->manager());
        $this->get(route('portal.reports'))->assertForbidden();
    }

    public function test_portal_pages_have_no_inline_code(): void
    {
        Settings::set('portal.comments_enabled', true, $this->superAdmin());
        $case = $this->makeCase($this->clientA);
        $this->actingAs($this->viewer($this->clientA));
        foreach ([route('dashboard', ['case' => $case->id]), route('portal.reports')] as $url) {
            $html = $this->get($url)->assertOk()
                ->assertSee('Not shown here: internal notes, analyst names, raw logs, internal IPs or other clients.')->getContent();
            $this->assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\bsrc=)/i', $html);
            $this->assertDoesNotMatchRegularExpression('/\sstyle="/i', $html);
            $this->assertDoesNotMatchRegularExpression('/<[^>]+\son[a-z]+="/i', $html);
        }
    }

    /** No marker, address or staff name planted in the internal record may reach the client. */
    private function assertClean(TestResponse $response): void
    {
        $this->assertCleanText($response->getContent());
    }

    private function assertCleanText(string $html): void
    {
        // Every planted marker is "zq" plus at least four letters (so a CSRF token or asset hash is not mistaken for one).
        $this->assertDoesNotMatchRegularExpression('/zq[a-z]{4,}/i', preg_replace('/name="_token" value="[^"]*"/', '', $html));
        $this->assertStringNotContainsString('203.0.113.77', $html);
        $this->assertStringNotContainsString('192.0.2.88', $html);
    }

    private function viewer(Client $client): User
    {
        return User::factory()->withRole(Role::ClientViewer)->forClients($client)->create(['name' => fake()->unique()->lexify('Viewer ??????')]);
    }

    private function analyst(string $name): User
    {
        return User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA)->twoFactorConfirmed()->create(['name' => $name]);
    }

    private function manager(): User
    {
        return User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create();
    }

    private function superAdmin(): User
    {
        return User::factory()->withRole(Role::SuperAdmin)->twoFactorConfirmed()->create();
    }

    private function makeCase(Client $client, array $attributes = []): IncidentCase
    {
        return IncidentCase::factory()->forIncident(Incident::factory()->forClient($client)->create())
            ->create($attributes + ['opened_at' => now()->subHour()]);
    }

    private function link(IncidentCase $case, string $eventType, int $count): void
    {
        Alert::factory()->count($count)->forClient($this->clientA)
            ->create(['incident_id' => $case->incident_id, 'status' => 'linked', 'event_type' => $eventType]);
    }
}
