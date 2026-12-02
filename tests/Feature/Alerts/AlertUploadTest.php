<?php

namespace Tests\Feature\Alerts;

use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Services\AlertSourceService;
use App\Support\AuditEvent;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Table 3.7 "Upload Alert File (CSV / JSON)" (IT Manager, Super Admin), FR-1, wireframe 09.
 */
class AlertUploadTest extends TestCase
{
    private const HEADER = 'external_id,source_tool,severity,title,event_type,asset,source_ip,destination_ip,destination_port,detected_at';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['code' => 'CLA']);
    }

    private function row(int $n, array $overrides = []): array
    {
        return array_merge([
            'external_id' => "fw-{$n}",
            'source_tool' => 'Firewall-01',
            'severity' => 'low',
            'title' => "Port scan {$n}",
            'event_type' => 'port_scan',
            'asset' => 'edge-fw',
            'source_ip' => '198.51.100.7',
            'destination_ip' => '192.0.2.1',
            'destination_port' => '443',
            'detected_at' => '2026-11-08T06:21:40Z',
        ], $overrides);
    }

    private function csv(array $rows, string $eol = "\n"): string
    {
        $lines = [self::HEADER];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(
                fn ($v) => str_contains((string) $v, ',') || str_contains((string) $v, '"') ? '"'.str_replace('"', '""', $v).'"' : $v,
                $row
            ));
        }

        return implode($eol, $lines).$eol;
    }

    private function upload(UploadedFile $file, ?Client $client = null): TestResponse
    {
        return $this->from(route('alerts.upload.create'))->followingRedirects()
            ->post(route('alerts.upload.store'), ['client_id' => ($client ?? $this->client)->id, 'file' => $file]);
    }

    public function test_only_it_manager_and_super_admin_can_upload(): void
    {
        foreach ([Role::ItManager, Role::SuperAdmin] as $role) {
            $this->actingAsRole($role);
            $this->get(route('alerts.upload.create'))->assertOk()->assertSee('Validate &amp; import', false);
        }

        foreach ([Role::SocAnalyst, Role::Auditor, Role::ClientViewer] as $role) {
            $this->actingAsRole($role, [$this->client]);
            $this->get(route('alerts.upload.create'))->assertForbidden();
            $this->post(route('alerts.upload.store'), ['client_id' => $this->client->id])->assertForbidden();
        }
    }

    public function test_valid_csv_and_json_files_are_ingested(): void
    {
        $this->actingAsRole(Role::ItManager);

        $this->upload(UploadedFile::fake()->createWithContent('valid.csv', $this->csv([$this->row(1), $this->row(2), $this->row(3)])))
            ->assertOk()->assertSee('Accepted')->assertSee('3 alerts');

        $json = json_encode([$this->row(4), $this->row(5), $this->row(6)]);
        $this->upload(UploadedFile::fake()->createWithContent('valid.json', $json))->assertOk();

        $this->assertSame(6, Alert::where('client_id', $this->client->id)->where('channel', 'upload')->count());
        $alert = Alert::where('external_id', 'fw-1')->sole();
        $this->assertSame('Firewall-01', $alert->source_tool);
        $this->assertSame(443, $alert->destination_port);
        $this->assertSame('fw-1,Firewall-01,low,Port scan 1,port_scan,edge-fw,198.51.100.7,192.0.2.1,443,2026-11-08T06:21:40Z', $alert->raw_payload);
    }

    public function test_excel_style_csv_is_accepted(): void
    {
        $this->actingAsRole(Role::ItManager);
        $rows = [$this->row(1, ['title' => 'Port scan, then block']), $this->row(2)];
        $excel = "\u{FEFF}".$this->csv($rows, "\r\n");

        $this->upload(UploadedFile::fake()->createWithContent('excel.csv', $excel))->assertOk();

        $this->assertSame(['Port scan 2', 'Port scan, then block'], Alert::orderBy('title')->pluck('title')->all());
        $this->assertSame(2, Alert::where('source_tool', 'Firewall-01')->count(), 'The BOM must not end up in the first column name');
    }

    public function test_bad_rows_are_rejected_with_row_numbers_and_good_rows_kept(): void
    {
        $this->actingAsRole(Role::ItManager);
        $rows = [$this->row(1), $this->row(2, ['severity' => 'urgent']), $this->row(3), $this->row(4, ['source_ip' => '999.0.0.1']), $this->row(5), $this->row(6)];
        $file = UploadedFile::fake()->createWithContent('clientA_alerts.csv', $this->csv($rows));

        // Spreadsheet numbering: the header is row 1, so the second alert is row 3.
        $this->upload($file)->assertOk()->assertSee('Row 3:')->assertSee('Row 5:')->assertSee('2 rows');

        $this->assertSame(4, Alert::count());
        $log = ActivityLog::where('event', AuditEvent::ALERT_REJECTED)->sole();
        $this->assertSame('upload', $log->properties['channel']);
        $this->assertSame('clientA_alerts.csv', $log->properties['filename']);
        $this->assertSame(hash('sha256', $this->csv($rows)), $log->properties['sha256']);
        $this->assertSame([3, 5], array_column($log->properties['errors'], 'row'));
        $this->assertSame($this->client->id, $log->client_id);
    }

    public function test_upload_rows_cannot_choose_their_client(): void
    {
        $this->actingAsRole(Role::ItManager);
        $other = Client::factory()->create();
        $json = json_encode([$this->row(1) + ['client_id' => $other->id, 'alert_source_id' => 1]]);

        $this->upload(UploadedFile::fake()->createWithContent('a.json', $json))->assertOk();

        $this->assertSame($this->client->id, Alert::sole()->client_id);
        $this->assertNull(Alert::sole()->alert_source_id);
    }

    public function test_unreadable_file_is_rejected_and_logged(): void
    {
        $this->actingAsRole(Role::ItManager);

        $this->upload(UploadedFile::fake()->createWithContent('broken.json', '[{"title": '))
            ->assertOk()->assertSee('The file is not valid JSON');

        $this->assertSame(0, Alert::count());
        $log = ActivityLog::where('event', AuditEvent::ALERT_REJECTED)->sole();
        $this->assertSame('invalid_file', $log->properties['reason']);
        $this->assertSame('broken.json', $log->properties['filename']);
    }

    public function test_limits(): void
    {
        $this->actingAsRole(Role::ItManager);

        $many = $this->csv(array_map(fn ($n) => $this->row($n), range(1, 1001)));
        $this->upload(UploadedFile::fake()->createWithContent('many.csv', $many))->assertSee('more than 1,000 alerts');

        $this->post(route('alerts.upload.store'), [
            'client_id' => $this->client->id, 'file' => UploadedFile::fake()->create('big.csv', 3000, 'text/csv'),
        ])->assertSessionHasErrors('file');

        $this->post(route('alerts.upload.store'), [
            'client_id' => $this->client->id, 'file' => UploadedFile::fake()->createWithContent('evil.php', '<?php echo 1;'),
        ])->assertSessionHasErrors('file');

        $missing = "severity,title\nlow,x\n";
        $this->upload(UploadedFile::fake()->createWithContent('cols.csv', $missing))->assertSee('missing the column');

        $this->assertSame(0, Alert::count());
    }

    public function test_upload_needs_an_active_client(): void
    {
        $this->actingAsRole(Role::ItManager);
        $inactive = Client::factory()->create(['is_active' => false]);

        $this->post(route('alerts.upload.store'), [
            'client_id' => $inactive->id, 'file' => UploadedFile::fake()->createWithContent('a.csv', $this->csv([$this->row(1)])),
        ])->assertSessionHasErrors('client_id');
    }

    public function test_upload_is_logged_with_file_hash_and_counts(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $content = $this->csv([$this->row(1), $this->row(1), $this->row(2, ['asset' => ''])]);

        $this->upload(UploadedFile::fake()->createWithContent('x.csv', $content));

        $log = ActivityLog::where('event', AuditEvent::ALERTS_UPLOADED)->sole();
        $this->assertSame($this->client->id, $log->client_id);
        $this->assertSame(hash('sha256', $content), $log->properties['sha256']);
        $this->assertSame(['accepted' => 1, 'duplicates' => 1, 'rejected' => 1], array_intersect_key(
            $log->properties, array_flip(['accepted', 'duplicates', 'rejected'])
        ));
    }

    public function test_error_log_lists_api_and_upload_rejections_and_shows_no_values(): void
    {
        $admin = $this->actingAsRole(Role::SuperAdmin);
        [, $key] = app(AlertSourceService::class)->register(['name' => 'WAF-01', 'client_id' => $this->client->id, 'type' => 'firewall_waf'], $admin);

        $this->withToken('anx_zzzzzzzz_'.str_repeat('B', 40))->postJson('/api/v1/alerts', ['alerts' => []])->assertUnauthorized();
        $this->withToken($key)->postJson('/api/v1/alerts', ['alerts' => [$this->row(1, ['title' => 'VISIBLE-SECRET', 'severity' => 'urgent'])]])->assertUnprocessable();
        $this->upload(UploadedFile::fake()->createWithContent('clientA_alerts.csv', $this->csv([$this->row(2, ['source_ip' => 'nope'])])));

        $this->flushHeaders();
        $page = $this->get(route('sources.index'))->assertOk()
            ->assertSee('Ingestion error log')
            ->assertSee('unknown key anx_zzzzzzzz')
            ->assertSee('API key not recognised')
            ->assertSee('WAF-01')
            ->assertSee('clientA_alerts.csv row 2')
            ->assertSee('The source ip field must be a valid IP address.');

        $this->assertStringNotContainsString('VISIBLE-SECRET', $page->getContent());
        $this->assertStringNotContainsString('urgent', $page->getContent());
    }

    public function test_error_log_period_filter(): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        $this->get(route('sources.index', ['period' => '7d']))->assertOk();
        $this->get(route('sources.index', ['period' => 'forever']))->assertSessionHasErrors('period');
    }

    public function test_template_is_downloadable_and_fictional(): void
    {
        $template = file_get_contents(public_path('samples/alerts-template.csv'));

        $this->assertStringStartsWith(self::HEADER, $template);
        preg_match_all('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', $template, $ips);
        foreach ($ips[0] as $ip) {
            $this->assertMatchesRegularExpression('/^(192\.0\.2|198\.51\.100|203\.0\.113)\./', $ip);
        }
    }

    public function test_sources_page_offers_the_upload_form(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        AlertSource::factory()->create();

        $this->get(route('sources.index'))->assertOk()
            ->assertSee('Upload alerts (CSV / JSON)')
            ->assertSee(route('alerts.upload.store'));
    }

    public function test_a_file_not_saved_as_utf8_is_refused_and_logged(): void
    {
        // Review I-4: Excel's default CSV is Windows-1252; "café" in an extra column caused a 500.
        $this->actingAsRole(Role::ItManager);
        $content = self::HEADER.",notes\n".implode(',', $this->row(1)).",caf\xE9\n";

        $this->upload(UploadedFile::fake()->createWithContent('cp1252.csv', $content))
            ->assertOk()->assertSee('CSV UTF-8');

        $this->assertSame(0, Alert::count());
        $this->assertSame('invalid_file', ActivityLog::where('event', AuditEvent::ALERT_REJECTED)->sole()->properties['reason']);
    }

    public function test_a_file_refused_by_type_or_size_is_also_logged(): void
    {
        // Found in manual test TC-18: refusals at form validation left no ALERT_REJECTED row.
        $this->actingAsRole(Role::ItManager);

        $this->post(route('alerts.upload.store'), [
            'client_id' => $this->client->id, 'file' => UploadedFile::fake()->createWithContent('evil.php', '<?php echo 1;'),
        ])->assertSessionHasErrors('file');
        $this->post(route('alerts.upload.store'), [
            'client_id' => $this->client->id, 'file' => UploadedFile::fake()->create('big.csv', 3000, 'text/csv'),
        ])->assertSessionHasErrors('file');

        $logs = ActivityLog::where('event', AuditEvent::ALERT_REJECTED)->orderBy('id')->get();
        $this->assertSame(['evil.php', 'big.csv'], $logs->map(fn ($l) => $l->properties['filename'])->all());
        $this->assertTrue($logs->every(fn ($l) => $l->properties['reason'] === 'invalid_file' && $l->properties['channel'] === 'upload'));
        $this->assertSame($this->client->id, $logs->first()->client_id);
    }
}
