<?php

namespace App\Http\Controllers;

use App\Enums\AlertChannel;
use App\Exceptions\InvalidAlertFile;
use App\Http\Requests\AlertUploadRequest;
use App\Models\Client;
use App\Services\ActivityLogger;
use App\Services\AlertFileParser;
use App\Services\AlertIngestor;
use App\Support\AlertPayload;
use App\Support\AuditEvent;
use App\Support\IngestResult;
use App\Support\RawLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Upload Alert File (CSV / JSON), Table 3.7: IT Manager and Super Admin (alerts.upload).
 * Same checks as the API: valid rows are stored, invalid rows refused with their row number.
 */
class AlertUploadController extends Controller
{
    /** At most this many row errors are shown on the page; all of them are counted and logged. */
    private const SHOWN_ERRORS = 20;

    public function __construct(
        private AlertFileParser $parser,
        private AlertIngestor $ingestor,
        private ActivityLogger $logger,
    ) {}

    public function create(): View
    {
        return view('alerts.upload', ['clients' => Client::where('is_active', true)->orderBy('name')->get()]);
    }

    public function store(AlertUploadRequest $request): RedirectResponse
    {
        $client = Client::findOrFail($request->validated('client_id'));
        $file = $request->file('file');
        $context = [
            'client' => $client,
            // The uploader chose this name; it is stored and shown as text only.
            'filename' => mb_substr(basename($file->getClientOriginalName()), 0, 100),
            'sha256' => hash_file('sha256', $file->getRealPath()),
        ];

        try {
            $rows = $this->parser->parse($file);
        } catch (InvalidAlertFile $e) {
            $this->ingestor->rejected(AlertChannel::Upload, 422, 'invalid_file', $context + [
                'errors' => [['errors' => ['file' => $e->getMessage()]]],
            ]);

            return back()->withInput()->withErrors(['file' => $e->getMessage()]);
        }

        $valid = [];
        $rejected = [];
        foreach ($rows as $row) {
            [$data, $errors] = match (true) {
                isset($row['data']['_columns']) => [null, ['row' => 'This row has '.$row['data']['_columns'].' values; the header has a different number.']],
                isset($row['data']['_not_object']) => [null, ['row' => 'Each alert must be a JSON object.']],
                isset($row['data']['_unencodable']) => [null, ['row' => RawLog::CANNOT_KEEP]],
                default => AlertPayload::check($row['data'], fromFile: true),
            };

            if ($data === null) {
                $rejected[] = ['row' => $row['line'], 'errors' => $errors];
            } else {
                $valid[] = ['data' => $data, 'raw' => $row['raw']];
            }
        }

        $result = $valid === [] ? new IngestResult : $this->ingestor->ingest(null, $client, $valid, AlertChannel::Upload);

        if ($rejected !== []) {
            $this->ingestor->rejected(AlertChannel::Upload, 422, 'invalid_fields', $context + ['errors' => $rejected]);
        }

        $this->logger->log(AuditEvent::ALERTS_UPLOADED, $client, [
            'client_id' => $client->id,
            'filename' => $context['filename'],
            'sha256' => $context['sha256'],
            'accepted' => count($result->createdIds),
            'duplicates' => $result->duplicates,
            'rejected' => count($rejected),
        ]);

        $shown = [];
        foreach ($rejected as $r) {
            foreach ($r['errors'] as $message) {
                $shown[] = "Row {$r['row']}: {$message}";
            }
        }

        return back()->with('upload_result', [
            'filename' => $context['filename'],
            'accepted' => count($result->createdIds),
            'duplicates' => $result->duplicates,
            'rejected' => count($rejected),
            'errors' => array_slice($shown, 0, self::SHOWN_ERRORS),
            'more' => max(0, count($shown) - self::SHOWN_ERRORS),
        ]);
    }
}
