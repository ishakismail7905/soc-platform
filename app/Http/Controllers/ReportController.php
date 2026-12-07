<?php

namespace App\Http\Controllers;

use App\Enums\ReportType;
use App\Http\Requests\GenerateReportRequest;
use App\Models\Client;
use App\Models\Report;
use App\Services\ActivityLogger;
use App\Services\ReportService;
use App\Support\AuditEvent;
use App\Support\ReportPeriod;
use App\Support\StoredFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports (wireframe 16, FR-16): generate, preview, list and download. The page is for holders of
 * reports.export; Client Viewers reach download() through the portal route, for monthly reports only.
 */
class ReportController extends Controller
{
    public function __construct(private ReportService $reports, private ActivityLogger $logger) {}

    /** With a report type in the query string the page also shows that report's preview. */
    public function index(Request $request): View
    {
        $user = $request->user();
        $errors = null;
        $preview = null;

        if ($request->query('type') !== null) {
            $validator = Validator::make($request->query(), GenerateReportRequest::rulesFor($user, $request->query('type')), GenerateReportRequest::MESSAGES);
            if ($validator->fails()) {
                $errors = $validator->errors();
            } else {
                $spec = GenerateReportRequest::toSpec($validator->validated(), $user);
                abort_unless($spec->allowedFor($user), 403);
                // A preview shows the same case detail as the PDF, so it is logged before it is shown.
                $this->logger->log(AuditEvent::SENSITIVE_VIEW, $spec->case, $spec->logProperties() + ['view' => 'report_preview'], $user);
                $preview = ['label' => $spec->type->label(), 'period' => $spec->period?->label()] + $this->reports->contents($spec);
            }
        }

        // What was just posted and refused, then the previewed report, then the defaults. Text only.
        $text = fn (string $key, string $default) => collect([$request->old($key), $request->query($key)])->first(fn ($value) => is_string($value)) ?? $default;
        $view = view('reports.index', [
            'types' => ReportType::cases(),
            'clients' => Client::visibleTo($user)->orderBy('name')->get(['id', 'name']),
            'form' => [
                'type' => $text('type', ReportType::MonthlyClient->value),
                'client_id' => $text('client_id', ''),
                'case' => $text('case', ''),
                'period' => $text('period', ReportPeriod::lastCompleted(ReportType::MonthlyClient)->lastDay()->format('Y-m-d')),
            ],
            'preview' => $preview,
            'reports' => Report::downloadableBy($user)->with(['client:id,name', 'generatedBy:id,name'])->orderByDesc('id')->paginate(25),
        ]);

        return $errors === null ? $view : $view->withErrors($errors);
    }

    public function store(GenerateReportRequest $request): RedirectResponse
    {
        $report = $this->reports->generate($request->spec(), $request->user());
        $period = $report->period_start === null ? '' : ', '.$report->periodLabel();

        return redirect()->route('reports.index')->with('status', "{$report->type->label()} generated: {$report->scopeLabel()}{$period}.");
    }

    /** Another client's report, an internal one asked for by a viewer, a missing one and a malformed id are the same 403. */
    public function download(Request $request, string $id): StreamedResponse
    {
        abort_unless(ctype_digit($id), 403);
        $report = Report::downloadableBy($request->user())->find($id) ?? abort(403);
        $subject = $report->incidentCase ?? $report;
        $details = array_filter([
            'client_id' => $report->client_id,
            'type' => $report->type->value,
            'report_id' => $report->id,
            'case' => $report->incidentCase?->reference(),
            'period' => $report->period_start === null ? null : $report->periodLabel(),
        ], fn ($value) => $value !== null);

        // The file must still be the one generated. If not, nothing is sent and the reason stays in the log.
        $mismatch = StoredFile::mismatch($report->stored_path, $report->size, $report->sha256);
        if ($mismatch !== null) {
            $this->logger->log(AuditEvent::REPORT_INTEGRITY_FAILED, $subject, $details + $mismatch, $request->user());
            abort(500);
        }

        // Logged before the file is sent, so the log row matches what left.
        $this->logger->log(AuditEvent::AUDIT_EXPORTED, $subject, $details + ['sha256' => $report->sha256], $request->user());

        return StoredFile::download($report->stored_path, $report->fileName(), $report->size, 'application/pdf');
    }
}
