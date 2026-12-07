<?php

namespace App\Console\Commands;

use App\Enums\ReportType;
use App\Models\Client;
use App\Models\Report;
use App\Services\ReportService;
use App\Support\ReportPeriod;
use App\Support\ReportSpec;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * The scheduled reports (FR-16). One per type, client and period: a period already covered is
 * skipped, and the database refuses a second one if two schedulers run at the same moment.
 */
class GenerateReports extends Command
{
    private const TYPES = ['daily' => ReportType::Daily, 'weekly' => ReportType::Weekly, 'monthly' => ReportType::MonthlyClient];

    protected $signature = 'soc:generate-reports
        {type : daily, weekly or monthly}
        {--period= : a date (YYYY-MM-DD) inside the period to report on; default is the last completed one}';

    protected $description = 'Generate the scheduled PDF reports, once per period';

    public function handle(ReportService $reports): int
    {
        $type = self::TYPES[$this->argument('type')] ?? null;
        if ($type === null) {
            $this->error('Type must be daily, weekly or monthly.');

            return self::FAILURE;
        }

        $date = $this->option('period');
        if ($date !== null && ! Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            $this->error('--period must be a date such as 2026-11-30.');

            return self::FAILURE;
        }

        $period = $date === null
            ? ReportPeriod::lastCompleted($type)
            : ReportPeriod::containing($type, Carbon::createFromFormat('Y-m-d', $date, config('app.timezone')));
        if (! $period->isOver()) {
            $this->error("{$period->label()} is not over yet.");

            return self::FAILURE;
        }

        $specs = $type === ReportType::MonthlyClient
            ? Client::where('is_active', true)->orderBy('id')->get()->map(fn (Client $c) => ReportSpec::monthlyClient($c, $period))
            : [ReportSpec::summary($type, $period)];

        $failed = 0;
        foreach ($specs as $spec) {
            $name = $type->label().', '.($spec->client?->name ?? 'all clients').', '.$period->label();

            if ($this->exists($spec)) {
                $this->line("Already made: {$name}");

                continue;
            }

            try {
                $reports->generate($spec, null);
                $this->info("Generated: {$name}");
            } catch (UniqueConstraintViolationException) {
                $this->line("Already made: {$name}");
            } catch (\Throwable $e) {
                // One client's problem must not cost the others their report.
                report($e);
                $this->error("Failed: {$name}");
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function exists(ReportSpec $spec): bool
    {
        return Report::whereNull('generated_by')->where('type', $spec->type)
            ->where('client_id', $spec->clientId()) // null means "all clients" here: where() turns it into IS NULL
            ->whereDate('period_start', $spec->period->start)->exists();
    }
}
