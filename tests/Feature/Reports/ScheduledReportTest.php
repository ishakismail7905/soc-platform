<?php

namespace Tests\Feature\Reports;

use App\Enums\ReportType;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Report;
use App\Services\ReportContents;
use App\Support\AuditEvent;
use App\Support\ReportSpec;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** FR-16: daily, weekly and monthly client reports made by the schedule (decision D-4), once per period. */
class ScheduledReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-12-01 07:00', 'Asia/Kuala_Lumpur')); // a Tuesday
    }

    public function test_daily_and_weekly_cover_the_last_completed_period_once(): void
    {
        foreach (['daily', 'daily', 'weekly', 'weekly'] as $type) {
            $this->artisan('soc:generate-reports', ['type' => $type])->assertSuccessful();
        }

        $this->assertSame(2, Report::count());
        $daily = Report::where('type', ReportType::Daily)->sole();
        $this->assertSame(['2026-11-30', '2026-11-30'], [$daily->period_start->toDateString(), $daily->period_end->toDateString()]);
        $weekly = Report::where('type', ReportType::Weekly)->sole();
        $this->assertSame(['2026-11-23', '2026-11-29'], [$weekly->period_start->toDateString(), $weekly->period_end->toDateString()]);
        $this->assertNull($daily->generated_by);
        $this->assertSame(2, ActivityLog::where('event', AuditEvent::REPORT_GENERATED)->count());
    }

    public function test_monthly_is_made_for_each_active_client(): void
    {
        $active = Client::factory()->count(2)->create();
        Client::factory()->create(['is_active' => false]);

        $this->artisan('soc:generate-reports', ['type' => 'monthly'])->assertSuccessful();
        $this->artisan('soc:generate-reports', ['type' => 'monthly'])->assertSuccessful();

        $this->assertEqualsCanonicalizing($active->modelKeys(), Report::pluck('client_id')->all());
        $this->assertSame('2026-11-01', Report::first()->period_start->toDateString());
    }

    public function test_one_clients_failure_does_not_stop_the_others(): void
    {
        [$bad, $good] = Client::factory()->count(2)->create()->all();
        $real = app(ReportContents::class);
        $this->mock(ReportContents::class)->shouldReceive('for')->andReturnUsing(function (ReportSpec $spec) use ($bad, $real) {
            return $spec->client->is($bad) ? throw new \RuntimeException('broken') : $real->for($spec);
        });

        $this->artisan('soc:generate-reports', ['type' => 'monthly'])->assertFailed();

        $this->assertSame([$good->id], Report::pluck('client_id')->all());
    }

    public function test_the_database_refuses_a_second_scheduled_report_for_a_period(): void
    {
        $this->artisan('soc:generate-reports', ['type' => 'daily'])->assertSuccessful();
        $copy = Report::sole()->replicate(['scheduled_key'])->forceFill(['stored_path' => 'reports/another.pdf']);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('reports_scheduled_key_unique');
        $copy->save();
    }

    public function test_period_option_and_bad_input(): void
    {
        $this->artisan('soc:generate-reports', ['type' => 'daily', '--period' => '2026-11-15'])->assertSuccessful();
        $this->assertSame('2026-11-15', Report::sole()->period_start->toDateString());

        // Unknown type, unreadable date, and a period that is not over yet.
        foreach ([['type' => 'yearly'], ['type' => 'daily', '--period' => 'soon'], ['type' => 'daily', '--period' => '2026-12-01']] as $input) {
            $this->artisan('soc:generate-reports', $input)->assertFailed();
        }
        $this->assertSame(1, Report::count());
    }

    public function test_the_schedule_runs_at_seven_myt(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'soc:generate-reports'))
            ->mapWithKeys(fn ($e) => [trim(last(explode('soc:generate-reports', $e->command))) => [$e->expression, (string) $e->timezone]]);

        $this->assertSame(['0 7 * * *', 'Asia/Kuala_Lumpur'], $events['daily']);
        $this->assertSame(['0 7 * * 1', 'Asia/Kuala_Lumpur'], $events['weekly']);
        $this->assertSame(['0 7 1 * *', 'Asia/Kuala_Lumpur'], $events['monthly']);
    }
}
