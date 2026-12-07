<?php

namespace App\Services;

use App\Enums\ReportType;
use App\Models\Report;
use App\Models\User;
use App\Support\AuditEvent;
use App\Support\PdfRenderer;
use App\Support\ReportSpec;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Makes the PDF reports (FR-16) and records each one with its SHA-256. */
class ReportService
{
    public function __construct(
        private ReportContents $contents,
        private PdfRenderer $renderer,
        private ActivityLogger $logger,
    ) {}

    /** The body template and its data, used by both the preview and the PDF. @return array{view: string, data: array<string, mixed>} */
    public function contents(ReportSpec $spec): array
    {
        return [
            'view' => match ($spec->type) {
                ReportType::Incident => 'reports.body.incident',
                ReportType::MonthlyClient => 'reports.body.monthly',
                default => 'reports.body.summary',
            },
            'data' => $this->contents->for($spec),
        ];
    }

    /** The document the PDF is made from. Staff names appear on internal reports only. */
    public function html(ReportSpec $spec, ?User $actor = null): string
    {
        return view('reports.pdf', [
            'type' => $spec->type,
            'subject' => match ($spec->type) {
                ReportType::Incident => $spec->case->reference(),
                ReportType::MonthlyClient => $spec->client->name,
                default => 'All clients',
            },
            'periodLabel' => $spec->period?->label(),
            'generatedAt' => now()->setTimezone(config('app.timezone')),
            'generatedBy' => $spec->type->isInternal() ? ($actor?->name ?? 'the schedule') : null,
            'body' => $this->contents($spec),
        ])->render();
    }

    /** A null actor is the scheduler. */
    public function generate(ReportSpec $spec, ?User $actor): Report
    {
        if ($actor !== null && ! $spec->allowedFor($actor)) {
            throw new AuthorizationException;
        }

        $pdf = $this->renderer->render($this->html($spec, $actor));
        $path = 'reports/'.Str::random(40).'.pdf';
        if (! Storage::disk('local')->put($path, $pdf)) {
            throw new \RuntimeException('The report file could not be stored.');
        }

        try {
            // The row and its log entry are written together or not at all.
            return DB::transaction(function () use ($spec, $actor, $path, $pdf) {
                $report = new Report;
                $report->forceFill([
                    'type' => $spec->type,
                    'client_id' => $spec->clientId(),
                    'case_id' => $spec->case?->id,
                    'period_start' => $spec->period?->start,
                    'period_end' => $spec->period?->lastDay(),
                    'generated_by' => $actor?->id,
                    'stored_path' => $path,
                    'size' => strlen($pdf),
                    'sha256' => hash('sha256', $pdf),
                ])->save();

                // An incident report belongs on its case's audit trail.
                $this->logger->log(AuditEvent::REPORT_GENERATED, $spec->case ?? $report, $spec->logProperties() + [
                    'report_id' => $report->id,
                    'scheduled' => $actor === null,
                    'size' => $report->size,
                    'sha256' => $report->sha256,
                ], $actor);

                return $report;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path); // no row points to it
            throw $e;
        }
    }
}
