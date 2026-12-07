<?php

namespace Tests\Feature\Reports;

use App\Enums\AlertSeverity;
use App\Enums\CaseNoteKind;
use App\Enums\CaseStatus;
use App\Enums\ReportType;
use App\Enums\Role;
use App\Enums\TargetFlag;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\Report;
use App\Models\User;
use App\Services\CaseService;
use App\Services\ReportService;
use App\Support\PdfRenderer;
use App\Support\ReportPeriod;
use App\Support\ReportSpec;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ReadsPdf;
use Tests\TestCase;

/** PDF reports (wireframe 16, FR-16, Plan 5 Task 4): content, who may have them, and how they leave. */
class ReportTest extends TestCase
{
    use ReadsPdf;

    private Client $clientA;

    private Client $clientB;

    private User $nadia;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-11-08 14:52', 'Asia/Kuala_Lumpur')); // a Sunday
        $this->clientA = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->clientB = Client::factory()->create(['code' => 'CLB', 'name' => 'Client B']);
        $this->nadia = User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create(['name' => 'Nadia K.']);
    }

    /** Review Focus 2. */
    public function test_report_download_is_scoped_and_logged(): void
    {
        $mine = $this->monthly($this->clientA);
        $foreign = $this->monthly($this->clientB);
        $daily = $this->generate(ReportSpec::summary(ReportType::Daily, $this->period(ReportType::Daily, '2026-11-07')));
        $incident = $this->generate(ReportSpec::incident($this->makeCase($this->clientA)));

        $viewer = User::factory()->withRole(Role::ClientViewer)->forClients($this->clientA)->create();
        $this->actingAs($viewer);
        $this->get(route('portal.reports'))->assertOk()->assertSee('October 2026')
            ->assertSee(route('portal.reports.download', $mine->id))
            ->assertDontSee(route('portal.reports.download', $foreign->id))
            ->assertDontSee(route('portal.reports.download', $incident->id));
        $this->get(route('dashboard'))->assertOk()->assertSee('October 2026')->assertSee(route('portal.reports.download', $mine->id));

        // Another client's report, a missing one, internal types (even about the viewer's own client) and junk: one 403.
        $missing = $this->get(route('portal.reports.download', 999999))->assertForbidden()->getContent();
        foreach ([$foreign->id, $daily->id, $incident->id, 'abc', '-1', '1.5'] as $id) {
            $this->assertSame($missing, $this->get(route('portal.reports.download', $id))->assertForbidden()->getContent());
        }
        $this->get(route('reports.download', $mine->id))->assertForbidden(); // the staff route
        $this->assertSame(0, ActivityLog::where('event', 'EXPORT')->count());

        $response = $this->get(route('portal.reports.download', $mine->id))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertDownload('monthly-client-report-cla-2026-10.pdf');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($mine->sha256, hash('sha256', $response->streamedContent()));

        $log = ActivityLog::where('event', 'EXPORT')->sole();
        $this->assertSame([$viewer->id, $this->clientA->id], [$log->user_id, $log->client_id]);
        $this->assertSame(['monthly_client', $mine->id, $mine->sha256], [$log->properties['type'], $log->properties['report_id'], $log->properties['sha256']]);

        // The file is on the private disk under a random name that no URL contains.
        $this->assertMatchesRegularExpression('#^reports/[A-Za-z0-9]{40}\.pdf$#', $mine->stored_path);
        $this->get('/storage/'.$mine->stored_path)->assertNotFound();

        // A viewer whose client link was removed has nothing (fail closed).
        $viewer->clients()->detach();
        $this->get(route('portal.reports.download', $mine->id))->assertForbidden();

        $this->actingAs($this->nadia);
        foreach ([$mine, $foreign, $daily, $incident] as $report) {
            $this->get(route('reports.download', $report->id))->assertOk();
        }
        $this->assertSame($missing = $this->get(route('reports.download', 999999))->assertForbidden()->getContent(),
            $this->get(route('reports.download', 'abc'))->assertForbidden()->getContent());
        $this->artisan('soc:audit-verify')->assertSuccessful();
    }

    /** Review Focus 4. */
    public function test_pdf_escapes_text_and_never_loads_remote_resources(): void
    {
        // A listener stands in for the attacker's server: any connection from the renderer would be waiting on it.
        ini_set('default_socket_timeout', '1');
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $url = 'http://'.stream_socket_get_name($server, false).'/x.png';
        $evil = '<img src="'.$url.'"><script>alert(1)</script>';

        $case = $this->makeCase($this->clientA, [
            'title' => $evil, 'client_summary' => $evil, 'status' => CaseStatus::Resolved, 'resolution_summary' => $evil,
            'root_cause' => $evil, 'opened_at' => Carbon::parse('2026-10-10 09:00'), 'resolved_at' => Carbon::parse('2026-10-11 09:00'),
        ]);
        Alert::factory()->forClient($this->clientA)->create([
            'incident_id' => $case->incident_id, 'status' => 'linked', 'title' => $evil, 'asset' => '<b>srv</b>', 'received_at' => Carbon::parse('2026-10-10 09:00'),
        ]);
        $service = app(ReportService::class);
        foreach ([
            ReportSpec::incident($case),
            ReportSpec::summary(ReportType::Daily, $this->period(ReportType::Daily, '2026-10-10')),
            ReportSpec::monthlyClient($this->clientA, $this->period(ReportType::MonthlyClient, '2026-10-01')),
        ] as $spec) {
            $html = $service->html($spec);
            $this->assertStringContainsString('&lt;img src=', $html);
            $this->assertDoesNotMatchRegularExpression('/<(img|script|link|iframe|object|a)\b/i', $html);
            $pdf = $this->pdf($this->generate($spec));
            $this->assertStringContainsString('<script>alert(1)</script>', preg_replace('/\s+/', '', $this->pdfText($pdf)));
        }

        // Even if markup got through, the renderer itself fetches, reads and runs nothing.
        $renderer = app(PdfRenderer::class);
        $options = $renderer->options();
        $this->assertFalse($options->isRemoteEnabled());
        $this->assertFalse($options->isPhpEnabled());
        $this->assertFalse($options->isJavascriptEnabled());
        foreach (['http://', 'https://', 'file://', 'data://'] as $protocol) {
            [$rule] = $options->getAllowedProtocols()[$protocol]['rules'];
            $this->assertFalse($rule($protocol.'anything')[0]);
        }
        $this->assertCount(4, $options->getAllowedProtocols());
        $this->assertSame([resource_path('views/reports')], $options->getChroot());

        $GLOBALS['pdf_php_ran'] = false;
        $pdf = $renderer->render('<html><head><link rel="stylesheet" href="'.$url.'"><style>@import url('.$url.'); body { background: url('.$url.') }</style></head><body>'
            .'<img src="'.$url.'"><img src="file://'.base_path('public/favicon.ico').'"><script type="text/php">$GLOBALS["pdf_php_ran"] = true;</script>'
            .'<script type="text/javascript">app.alert(1)</script><p>Rendered</p></body></html>');
        $this->assertStringContainsString('Rendered', $this->pdfText($pdf));
        $this->assertFalse($GLOBALS['pdf_php_ran']);
        $this->assertStringNotContainsString('/JavaScript', $pdf);

        $read = [$server];
        $none = null;
        $this->assertSame(0, stream_select($read, $none, $none, 0, 200000), 'The renderer opened a connection');
        fclose($server);
    }

    public function test_each_report_type_restricted_by_role(): void
    {
        $case = $this->makeCase($this->clientA);
        $forms = [
            'incident' => ['type' => 'incident', 'case' => $case->reference()],
            'daily' => ['type' => 'daily', 'period' => '2026-11-07'],
            'weekly' => ['type' => 'weekly', 'period' => '2026-11-01'],
            'monthly_client' => ['type' => 'monthly_client', 'client_id' => $this->clientA->id, 'period' => '2026-10-31'],
        ];
        $this->assertEqualsCanonicalizing(array_column(ReportType::cases(), 'value'), array_keys($forms));

        $expected = 0;
        foreach ([Role::ItManager, Role::SuperAdmin] as $role) {
            $user = $this->actingAsRole($role);
            $this->get(route('reports.index'))->assertOk();
            foreach ($forms as $type => $form) {
                $this->post(route('reports.store'), $form)->assertSessionHasNoErrors()->assertRedirect(route('reports.index'));
                $report = Report::latest('id')->first();
                $this->assertSame([$type, $user->id], [$report->type->value, $report->generated_by]);
                $this->get(route('reports.download', $report->id))->assertOk();
                $expected++;
            }
        }
        $this->assertSame($expected, Report::count());
        $this->assertSame($expected, ActivityLog::where('event', 'REPORT_GENERATED')->count());

        $ids = Report::pluck('id', 'type');
        foreach ([Role::SocAnalyst, Role::ClientViewer, Role::Auditor] as $role) {
            $user = $this->actingAsRole($role, $role === Role::Auditor ? [] : [$this->clientA]);
            $this->get(route('reports.index'))->assertForbidden();
            foreach ($forms as $type => $form) {
                $this->post(route('reports.store'), $form)->assertForbidden();
                $this->get(route('reports.index', $form))->assertForbidden();
                $this->get(route('reports.download', $ids[$type]))->assertForbidden();
                $portal = $this->get(route('portal.reports.download', $ids[$type]));
                $role === Role::ClientViewer && $type === 'monthly_client' ? $portal->assertOk() : $portal->assertForbidden();
            }
            // The service refuses too, whatever route called it.
            try {
                app(ReportService::class)->generate(ReportSpec::incident($case), $user);
                $this->fail('The service made a report for '.$role->value);
            } catch (AuthorizationException) {
            }
        }
        $this->assertSame($expected, Report::count());

        auth()->logout();
        $this->get(route('reports.index'))->assertRedirect(route('login'));
    }

    public function test_incident_report_contains_full_timeline(): void
    {
        $aiman = User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA)->twoFactorConfirmed()->create(['name' => 'Aiman R.']);
        $case = $this->makeCase($this->clientA, ['title' => 'Brute force on vpn-gw-01', 'assigned_to' => $aiman->id, 'opened_at' => now()]);
        $alert = Alert::factory()->forClient($this->clientA)->create(['incident_id' => $case->incident_id, 'status' => 'linked', 'asset' => 'vpn-gw-01', 'source_ip' => '203.0.113.45', 'raw_payload' => 'RAWLOGLINE']);
        $unlinked = Alert::factory()->forClient($this->clientA)->create(['incident_id' => $case->incident_id, 'status' => 'false_positive']);
        $service = app(CaseService::class);
        $this->travel(5)->minutes();
        $service->acknowledge($case, $aiman);
        $this->travel(5)->minutes();
        $service->addNote($case, CaseNoteKind::Action, 'Blocked the address on the firewall', $aiman);
        $service->resolve($case, ['root_cause' => 'Weak password', 'resolution_summary' => 'Account secured', 'lessons_learned' => 'Enforce 2FA on the VPN'], $aiman);
        $this->travel(5)->minutes();
        $service->returnToAnalyst($case, 'Check other accounts', $this->nadia);
        $service->resolve($case, ['root_cause' => 'Weak password', 'resolution_summary' => 'Account secured', 'lessons_learned' => 'Enforce 2FA on the VPN'], $aiman);
        $service->close($case, $this->nadia);

        $this->actingAs($this->nadia);
        $this->get(route('cases.show', $case->id))->assertOk()
            ->assertSee('Generate incident report')->assertDontSee('arrives in Sprint 5')
            ->assertSee('action="'.route('reports.store').'"', false);
        $this->post(route('reports.store'), ['type' => 'incident', 'case' => (string) $case->id])->assertSessionHasNoErrors();

        $report = Report::sole();
        $this->assertSame([$case->id, $this->clientA->id, null, null], [$report->case_id, $report->client_id, $report->period_start, $report->period_end]);
        $text = $this->flat($this->pdfText($this->pdf($report)));
        foreach (['Internal · not for the client', $case->reference(), 'Brute force on vpn-gw-01', 'Client A', 'Aiman R.', $alert->reference(), 'vpn-gw-01', '203.0.113.45',
            'Acknowledged; status Open → In Progress', 'Blocked the address on the firewall', 'Check other accounts',
            'Returned to the analyst', 'Resolution accepted; status Resolved → Closed', 'Weak password', 'Account secured', 'Enforce 2FA on the VPN', 'Generated by Nadia K.'] as $expected) {
            $this->assertStringContainsString($this->flat($expected), $text, $expected);
        }
        $this->assertStringNotContainsString($unlinked->reference().' ', $text);
        $this->assertStringNotContainsString('RAWLOGLINE', $text);
        // Oldest first.
        $this->assertLessThan(strpos($text, $this->flat('Returned to the analyst')), strpos($text, $this->flat('Acknowledged; status')));

        // On the case's own audit trail.
        $log = ActivityLog::where('event', 'REPORT_GENERATED')->sole();
        $this->assertSame([$case->id, $case->getMorphClass(), $report->id], [$log->subject_id, $log->subject_type, $log->properties['report_id']]);
        $this->get(route('cases.show', [$case->id, 'tab' => 'audit']))->assertSee('REPORT_GENERATED');
        $this->actingAsRole(Role::Auditor);
        $this->get(route('audit.cases', ['case' => $case->reference()]))->assertOk()->assertSee('REPORT_GENERATED');
    }

    public function test_monthly_report_numbers_cover_one_client_and_one_myt_month(): void
    {
        $met = ['ack_flag' => TargetFlag::Met, 'resolve_flag' => TargetFlag::Met];
        $first = Carbon::parse('2026-10-01 00:00');
        $last = Carbon::parse('2026-10-31 23:59:59');
        $resolved = fn (Carbon $opened, array $extra = []) => [
            'status' => CaseStatus::Closed, 'opened_at' => $opened, 'acknowledged_at' => $opened->copy()->addMinutes(10), 'resolved_at' => $opened->copy()->addHours(2),
        ] + $extra;
        $a = $this->makeCase($this->clientA, $resolved($first, $met + ['severity' => AlertSeverity::High]));
        $b = $this->makeCase($this->clientA, $resolved($first->copy()->addDays(9), ['ack_flag' => TargetFlag::Breached, 'resolve_flag' => TargetFlag::Met, 'severity' => AlertSeverity::Low]));
        $c = $this->makeCase($this->clientA, ['opened_at' => $last, 'severity' => AlertSeverity::Low]);
        // Opened in September, resolved in October: listed and counted as resolved, not as opened.
        $d = $this->makeCase($this->clientA, ['status' => CaseStatus::Resolved, 'opened_at' => $first->copy()->subDay(), 'resolved_at' => $first->copy()->addDay()] + $met);
        // Not in this report.
        $this->makeCase($this->clientA, ['opened_at' => $first->copy()->subSecond()]);
        $this->makeCase($this->clientA, ['opened_at' => $last->copy()->addSecond()]);
        $this->makeCase($this->clientA, ['opened_at' => $first, 'status' => CaseStatus::Merged]);
        $this->makeCase($this->clientB, $resolved($first, $met));
        foreach ([[$this->clientA, $first], [$this->clientA, $last], [$this->clientA, $first->copy()->subSecond()], [$this->clientB, $first]] as [$client, $at]) {
            Alert::factory()->forClient($client)->create(['received_at' => $at]);
        }

        $this->actingAs($this->nadia);
        $page = $this->get(route('reports.index', ['type' => 'monthly_client', 'client_id' => $this->clientA->id, 'period' => '2026-10-15']))->assertOk()
            ->assertSee('Preview: monthly client report')->assertSee('October 2026');
        $data = $page->viewData('preview')['data'];
        $this->assertSame([3, 3], [$data['opened'], $data['resolved']]);
        $this->assertSame(['critical' => 0, 'high' => 1, 'medium' => 0, 'low' => 2], $data['severity']);
        $this->assertSame(['judged' => 3, 'met' => 2, 'percent' => 67], $data['targets']);
        $this->assertSame(['10 min', '2 h'], [$data['mtta'], $data['mttr']]);
        $this->assertSame([2, 1], [$data['alerts'], $data['alertsBefore']]);
        $this->assertSame([1, 0, 0, 0, 1], array_column($data['trend'], 'alerts'));
        $this->assertSame([1, 1, 0, 0, 1], array_column($data['trend'], 'cases'));
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id, $d->id], $data['cases']->pluck('id')->all());
    }

    public function test_daily_and_weekly_summaries(): void
    {
        $monday = Carbon::parse('2026-10-26 00:00');
        $sunday = Carbon::parse('2026-11-01 23:59:59');
        $this->makeCase($this->clientA, ['title' => 'Monday case', 'opened_at' => $monday, 'severity' => AlertSeverity::Critical, 'ack_flag' => TargetFlag::Breached]);
        $this->makeCase($this->clientB, ['title' => 'Sunday case', 'opened_at' => $sunday, 'severity' => AlertSeverity::Low, 'status' => CaseStatus::Resolved, 'resolved_at' => $sunday]);
        $this->makeCase($this->clientA, ['title' => 'Too early', 'opened_at' => $monday->copy()->subSecond()]);
        $this->makeCase($this->clientA, ['title' => 'Too late', 'opened_at' => $sunday->copy()->addSecond()]);
        Alert::factory()->count(2)->forClient($this->clientA)->create(['received_at' => $monday, 'source_ip' => '203.0.113.9']);
        Alert::factory()->internal()->create(['received_at' => $sunday]);
        Alert::factory()->forClient($this->clientA)->create(['received_at' => $monday->copy()->subSecond()]);

        $this->actingAs($this->nadia);
        // Any day of the week gives its Monday to Sunday.
        $page = $this->get(route('reports.index', ['type' => 'weekly', 'period' => '2026-10-28']))->assertOk()
            ->assertSee('26 Oct – 1 Nov 2026')->assertSee('Monday case')->assertSee('Sunday case')->assertDontSee('Too early')->assertDontSee('Too late');
        $data = $page->viewData('preview')['data'];
        $this->assertSame([3, 2, 1], [$data['alerts'], $data['opened'], $data['resolved']]);
        $this->assertSame([2, 0, 0, 0, 0, 0, 1], array_column($data['trend'], 'alerts'));
        $this->assertSame(['met' => 0, 'breached' => 1], $data['ackTargets']);
        $this->assertSame(['label' => '203.0.113.9', 'count' => 2], $data['top']['Source IPs'][0]);
        $this->assertEquals([['Client A', 2, 1, 0], ['Client B', 0, 1, 1], ['Internal (SOC Platform)', 1, 0, 0]], array_map('array_values', $data['clients']));

        $day = $this->get(route('reports.index', ['type' => 'daily', 'period' => '2026-11-01']))->assertOk()
            ->assertSee('1 Nov 2026')->assertSee('Sunday case')->assertDontSee('Monday case')->assertDontSee('Too late')->viewData('preview')['data'];
        $this->assertSame([1, 1, 1], [$day['alerts'], $day['opened'], $day['resolved']]);
    }

    public function test_reports_page_form_preview_and_list(): void
    {
        $case = $this->makeCase($this->clientA, ['title' => 'Planted <b>title</b>']);
        $this->actingAs($this->nadia);
        $html = $this->get(route('reports.index'))->assertOk()
            ->assertSeeInOrder(['Generate report', 'Incident report (full timeline)', 'Daily summary', 'Weekly summary', 'Monthly client report (PDF)', 'IT Manager, Super Admin, that Client Viewer', 'Preview', 'Generate PDF', 'Generated reports'])
            ->getContent();
        $this->assertMatchesRegularExpression('/aria-current="page"[^>]*>\s*Reports/', $html);
        $this->assertSame(0, ActivityLog::where('event', 'SENSITIVE_VIEW')->count());

        // Opening a preview is logged, and stores nothing.
        $html = $this->get(route('reports.index', ['type' => 'incident', 'case' => $case->reference()]))->assertOk()
            ->assertSee('Planted <b>title</b>')->assertDontSee('Planted <b>title</b>', false)->getContent();
        $log = ActivityLog::where('event', 'SENSITIVE_VIEW')->sole();
        $this->assertSame([$this->nadia->id, $case->id, 'incident'], [$log->user_id, $log->subject_id, $log->properties['type']]);
        $this->assertSame(0, Report::count());
        $this->assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\bsrc=)/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<style\b|\sstyle="|<[^>]+\son[a-z]+="/i', $html);

        $bad = [
            [['type' => 'payroll'], 'type'],
            [['type' => ['daily']], 'type'],
            [['type' => 'incident'], 'case'],
            [['type' => 'incident', 'case' => 'CASE-999999'], 'case'],
            [['type' => 'incident', 'case' => ['1']], 'case'],
            [['type' => 'daily'], 'period'],
            [['type' => 'daily', 'period' => '2026-11-09'], 'period'],       // tomorrow
            [['type' => 'daily', 'period' => '../../etc'], 'period'],
            [['type' => 'monthly_client', 'period' => '2026-10-01'], 'client_id'],
            [['type' => 'monthly_client', 'period' => '2026-10-01', 'client_id' => 999999], 'client_id'],
            [['type' => 'monthly_client', 'period' => '2026-11-01', 'client_id' => $this->clientA->id], 'period'], // month not over
        ];
        foreach ($bad as [$input, $field]) {
            $this->post(route('reports.store'), $input)->assertSessionHasErrors($field);
            $this->assertNull($this->get(route('reports.index', $input))->assertOk()->viewData('preview'));
            $this->travel(61)->seconds(); // clear of the rate limit
        }
        $this->assertSame(0, Report::count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->post(route('reports.store'), ['type' => 'weekly', 'period' => '2026-11-01'])->assertRedirect(route('reports.index'));
        $this->get(route('reports.index'))->assertSeeInOrder(['Generated reports', 'Weekly summary', 'All clients', '26 Oct – 1 Nov 2026', 'Nadia K.', '08 Nov', 'Download']);
    }

    public function test_generating_is_rate_limited(): void
    {
        $this->actingAs($this->nadia);
        for ($i = 0; $i < 10; $i++) {
            $this->post(route('reports.store'), ['type' => 'payroll'])->assertRedirect();
        }
        $this->post(route('reports.store'), ['type' => 'daily', 'period' => '2026-11-07'])->assertTooManyRequests();
        $this->assertSame(0, Report::count());
    }

    public function test_changed_or_missing_file_is_never_sent(): void
    {
        $report = $this->monthly($this->clientA);
        $this->actingAs($this->nadia);
        Storage::disk('local')->put($report->stored_path, str_repeat('x', $report->size)); // same size, other content
        $this->get(route('reports.download', $report->id))->assertStatus(500);
        Storage::disk('local')->delete($report->stored_path);
        $this->get(route('reports.download', $report->id))->assertStatus(500);

        $this->assertSame(0, ActivityLog::where('event', 'EXPORT')->count());
        $logs = ActivityLog::where('event', 'REPORT_INTEGRITY_FAILED')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame([$report->id, $report->sha256], [$logs[0]->properties['report_id'], $logs[0]->properties['expected_sha256']]);
        $this->assertNull($logs[1]->properties['actual_sha256']);
    }

    public function test_reports_are_append_only(): void
    {
        $report = $this->monthly($this->clientA);
        foreach ([fn () => $report->forceFill(['client_id' => $this->clientB->id])->save(), fn () => $report->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('The model allowed a change');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
        foreach ([fn () => DB::table('reports')->update(['client_id' => $this->clientB->id]), fn () => DB::table('reports')->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('The database allowed a change');
            } catch (QueryException $e) {
                $this->assertStringContainsString('reports is append-only', $e->getMessage());
            }
        }
        $this->assertSame($this->clientA->id, Report::sole()->client_id);
    }

    public function test_portal_lists_the_newest_report_of_each_month(): void
    {
        $old = $this->monthly($this->clientA);
        $new = $this->monthly($this->clientA);
        $september = $this->monthly($this->clientA, '2026-09-01');
        $this->actingAs(User::factory()->withRole(Role::ClientViewer)->forClients($this->clientA)->create());
        $this->get(route('portal.reports'))->assertOk()->assertSeeInOrder(['October 2026', 'September 2026'])
            ->assertSee(route('portal.reports.download', $new->id))->assertSee(route('portal.reports.download', $september->id))
            ->assertDontSee(route('portal.reports.download', $old->id))->assertDontSee('Nadia');
    }

    private function monthly(Client $client, string $day = '2026-10-01'): Report
    {
        return $this->generate(ReportSpec::monthlyClient($client, $this->period(ReportType::MonthlyClient, $day)));
    }

    private function generate(ReportSpec $spec): Report
    {
        return app(ReportService::class)->generate($spec, $this->nadia);
    }

    private function period(ReportType $type, string $day): ReportPeriod
    {
        return ReportPeriod::containing($type, Carbon::parse($day));
    }

    private function pdf(Report $report): string
    {
        return Storage::disk('local')->get($report->stored_path);
    }

    /** Without whitespace, because a PDF breaks lines wherever the column ends. */
    private function flat(string $text): string
    {
        return preg_replace('/\s+/u', '', $text);
    }

    private function makeCase(Client $client, array $attributes = []): IncidentCase
    {
        return IncidentCase::factory()->forIncident(Incident::factory()->forClient($client)->create())
            ->create($attributes + ['opened_at' => now()->subHour()]);
    }
}
