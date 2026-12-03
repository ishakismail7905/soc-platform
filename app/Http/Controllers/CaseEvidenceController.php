<?php

namespace App\Http\Controllers;

use App\Http\Requests\Cases\AttachEvidenceRequest;
use App\Models\CaseEvidence;
use App\Models\IncidentCase;
use App\Services\ActivityLogger;
use App\Services\CaseService;
use App\Support\AuditEvent;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Evidence files on a case (D-4, Review Focus 2). Uploads are the assignee's; downloads are open
 * to anyone who can view the case. A file is only ever sent as an attachment of type
 * application/octet-stream with nosniff, so a browser never renders or runs it, whatever it holds.
 */
class CaseEvidenceController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private CaseService $cases, private ActivityLogger $logger) {}

    public function store(AttachEvidenceRequest $request, string $id): RedirectResponse
    {
        $case = $this->visibleCase($request, $id);
        $this->authorize('work', $case);

        $evidence = $this->cases->addEvidence($case, $request->file('file'), $request->user());

        return redirect()->route('cases.show', [$case->id, 'tab' => 'evidence'])
            ->with('status', "{$evidence->original_name} attached to {$case->reference()}.");
    }

    public function download(Request $request, string $id, string $evidenceId): StreamedResponse
    {
        $case = $this->visibleCase($request, $id);
        $this->authorize('view', $case);
        abort_unless(ctype_digit($evidenceId), 403);
        // Looked up through the case, so another case's file cannot be fetched through this URL.
        $evidence = CaseEvidence::where('case_id', $case->id)->find($evidenceId) ?? abort(403);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($evidence->stored_path), 404);

        // Review finding F6: the file must still be the one uploaded. A size or SHA-256 mismatch is
        // logged and nothing is sent; the user gets the generic error page, not the reason.
        $actual = ['size' => (int) $disk->size($evidence->stored_path), 'sha256' => $this->sha256($disk, $evidence->stored_path)];
        if ($actual['size'] !== (int) $evidence->size || ! hash_equals($evidence->sha256, $actual['sha256'])) {
            $this->logger->log(AuditEvent::EVIDENCE_INTEGRITY_FAILED, $case, [
                'client_id' => $case->client_id,
                'case' => $case->reference(),
                'evidence_id' => $evidence->id,
                'file' => $evidence->original_name,
                'expected_size' => (int) $evidence->size,
                'actual_size' => $actual['size'],
                'expected_sha256' => $evidence->sha256,
                'actual_sha256' => $actual['sha256'],
            ], $request->user());
            abort(500);
        }

        // Logged before the file is sent, like the CSV exports, so the log row matches what left.
        $this->logger->log(AuditEvent::AUDIT_EXPORTED, $case, [
            'client_id' => $case->client_id,
            'type' => 'case_evidence',
            'case' => $case->reference(),
            'evidence_id' => $evidence->id,
            'file' => $evidence->original_name,
            'sha256' => $evidence->sha256,
        ], $request->user());

        return response()->streamDownload(function () use ($disk, $evidence) {
            $stream = $disk->readStream($evidence->stored_path);
            fpassthru($stream);
            fclose($stream);
        }, CaseService::displayName($evidence->original_name), [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Length' => (string) $evidence->size,
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** SHA-256 of the stored file, read as a stream so a large file is not loaded into memory. */
    private function sha256(Filesystem $disk, string $path): string
    {
        $stream = $disk->readStream($path);
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }

    /** Same 403 for another client's case and a missing one. */
    private function visibleCase(Request $request, string $id): IncidentCase
    {
        abort_unless(ctype_digit($id), 403);

        return IncidentCase::visibleTo($request->user())->find($id) ?? abort(403);
    }
}
