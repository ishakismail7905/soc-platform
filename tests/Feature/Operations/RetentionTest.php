<?php

namespace Tests\Feature\Operations;

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Support\Settings;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Retention and purge (NFR-7, Plan 6 Review Focus 2): alerts 90 days online, then archived for a
 * year. What protects a case, and the activity log, is never touched.
 */
class RetentionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_retention_keeps_case_evidence_and_never_touches_the_audit_log(): void
    {
        $recent = $this->alert(now()->subDays(89));
        $old = [$this->alert(now()->subDays(91)), $this->alert(now()->subDays(200))];
        $open = $this->alert(now()->subYears(3), $this->case(CaseStatus::Open));
        $resolved = $this->alert(now()->subYears(3), $this->case(CaseStatus::Resolved));
        $closedRecently = $this->alert(now()->subYears(3), $this->case(CaseStatus::Closed, now()->subYears(2)->addDay()));
        $closedLongAgo = $this->alert(now()->subYears(3), $this->case(CaseStatus::Closed, now()->subYears(2)->subDay()));
        $mergedRecently = $this->alert(now()->subYears(3), $this->case(CaseStatus::Merged));
        $noCase = $this->alert(now()->subYears(3), Incident::factory()->create());
        $this->actingAsRole(Role::SuperAdmin);
        $this->get('/no-access-here');
        $logRows = DB::table('activity_logs')->orderBy('id')->get()->all();
        $cases = IncidentCase::count();

        $this->artisan('soc:retention')->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            [$recent->id, $open->id, $resolved->id, $closedRecently->id, $mergedRecently->id, $noCase->id],
            Alert::pluck('id')->all()
        );
        $this->assertSame($cases, IncidentCase::count());

        // The archive holds exactly what was deleted, byte for byte, and its hash is in the log.
        [$file, $manifest] = $this->archive();
        $rows = $this->lines($file);
        $deleted = collect([...$old, $closedLongAgo]);
        $this->assertEqualsCanonicalizing($deleted->pluck('id')->all(), array_column($rows, 'id'));
        $this->assertEqualsCanonicalizing($deleted->pluck('raw_payload')->all(), array_column($rows, 'raw_payload'));
        $this->assertSame($deleted->pluck('raw_hash', 'id')->sortKeys()->all(), collect($manifest['alerts'])->pluck('raw_hash', 'id')->sortKeys()->all());
        $this->assertSame(hash('sha256', Storage::disk('local')->get($file)), $manifest['sha256']);

        $archived = ActivityLog::where('event', 'RETENTION_ARCHIVED')->sole();
        $this->assertSame($manifest['sha256'], $archived->properties['sha256']);
        $purged = ActivityLog::where('event', 'RETENTION_PURGED')->sole();
        $this->assertSame(3, $purged->properties['alerts']);
        $this->assertLessThan($purged->id, $archived->id);

        // Earlier log rows are unchanged and the chain holds.
        $this->assertEquals($logRows, DB::table('activity_logs')->orderBy('id')->limit(count($logRows))->get()->all());
        $this->artisan('soc:audit-verify')->assertSuccessful();
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->alert(now()->subDays(91));

        $this->artisan('soc:retention --dry-run')->expectsOutputToContain('1 alert would be archived and deleted')->assertSuccessful();

        $this->assertSame(1, Alert::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_settings_decide_the_periods(): void
    {
        $admin = $this->actingAsRole(Role::SuperAdmin);
        $this->alert(now()->subDays(91));
        $closed = $this->alert(now()->subYears(5), $this->case(CaseStatus::Closed, now()->subYears(3)));
        Settings::setMany([Settings::ALERTS_ONLINE_DAYS => 120, Settings::CASES_YEARS => 4], $admin, 'Longer contract');

        $this->artisan('soc:retention')->assertSuccessful();
        $this->assertSame(2, Alert::count());

        Settings::setMany([Settings::ALERTS_ONLINE_DAYS => 120, Settings::CASES_YEARS => 2], $admin, 'Back to normal');
        $this->artisan('soc:retention')->assertSuccessful();
        $this->assertModelMissing($closed);
    }

    public function test_the_source_clock_does_not_decide(): void
    {
        $this->alert(now()->subDay(), null, ['detected_at' => now()->subYears(5)]);

        $this->artisan('soc:retention')->assertSuccessful();

        $this->assertSame(1, Alert::count());
    }

    /** If the archive cannot be written or read back, the alerts stay. */
    public function test_nothing_is_deleted_when_the_archive_fails(): void
    {
        $this->alert(now()->subDays(91));
        $disk = \Mockery::mock(Storage::disk('local'))->makePartial();
        $disk->shouldReceive('put')->andReturn(false);
        Storage::set('local', $disk);

        $this->artisan('soc:retention')->assertFailed();

        $this->assertSame(1, Alert::count());
        $this->assertSame(0, ActivityLog::where('event', 'RETENTION_PURGED')->count());
    }

    public function test_archive_files_are_deleted_after_the_archive_period(): void
    {
        $this->alert(now()->subDays(91));
        $this->artisan('soc:retention');
        [$file] = $this->archive();

        $this->travel(364)->days();
        $this->artisan('soc:retention')->assertSuccessful();
        Storage::disk('local')->assertExists($file);

        $this->travel(2)->days();
        $this->artisan('soc:retention')->assertSuccessful();
        $this->assertSame([], Storage::disk('local')->allFiles('archive'));
        $log = ActivityLog::where('event', 'RETENTION_PURGED')->latest('id')->first();
        $this->assertSame($file, $log->properties['archive_file']);
    }

    /** The trigger is never dropped. Without the purge flag, or for a recent alert, a delete still fails. */
    public function test_database_still_refuses_other_deletes(): void
    {
        $old = $this->alert(now()->subDays(91));
        $recent = $this->alert(now()->subDays(20));

        $this->assertDeleteRefused($old);
        DB::statement('SET @soc_retention_purge = 1');
        $this->assertDeleteRefused($recent);
        DB::statement('SET @soc_retention_purge = NULL');

        $this->artisan('soc:retention');
        $this->assertDeleteRefused($recent); // the flag does not outlive the purge
        $this->assertNull(DB::selectOne('SELECT @soc_retention_purge AS flag')->flag);
    }

    public function test_a_case_whose_alerts_were_purged_still_opens(): void
    {
        $incident = $this->case(CaseStatus::Closed, now()->subYears(3));
        $this->alert(now()->subYears(4), $incident);
        $this->artisan('soc:retention');
        $this->assertSame(0, Alert::count());

        $this->actingAsRole(Role::SuperAdmin);
        $this->get(route('cases.show', $incident->incidentCase->id))->assertOk();
        $this->get(route('incidents.show', $incident->id))->assertOk();
    }

    private function assertDeleteRefused(Alert $alert): void
    {
        try {
            DB::table('alerts')->where('id', $alert->id)->delete();
            $this->fail('The alert could be deleted');
        } catch (QueryException $e) {
            $this->assertStringContainsString('alerts are append-only', $e->getMessage());
        }
    }

    private function alert(CarbonInterface $receivedAt, ?Incident $incident = null, array $state = []): Alert
    {
        $alert = Alert::factory()->create(['received_at' => $receivedAt, 'detected_at' => $receivedAt, ...$state]);
        if ($incident) {
            $alert->forceFill(['incident_id' => $incident->id, 'status' => 'linked'])->save();
        }

        return $alert;
    }

    private function case(CaseStatus $status, ?CarbonInterface $closedAt = null): Incident
    {
        $case = IncidentCase::factory()->create();
        $case->forceFill(['status' => $status, 'closed_at' => $closedAt])->save();

        return $case->incident;
    }

    /** @return array{0: string, 1: array} the only archive file and its manifest */
    private function archive(): array
    {
        $files = collect(Storage::disk('local')->allFiles('archive'));
        $file = $files->filter(fn ($f) => str_ends_with($f, '.jsonl.gz'))->sole();

        return [$file, json_decode(Storage::disk('local')->get("{$file}.manifest.json"), true)];
    }

    private function lines(string $file): array
    {
        return array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", gzdecode(Storage::disk('local')->get($file)))));
    }
}
