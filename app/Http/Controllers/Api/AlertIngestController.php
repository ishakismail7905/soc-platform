<?php

namespace App\Http\Controllers\Api;

use App\Enums\AlertChannel;
use App\Http\Controllers\Controller;
use App\Models\AlertSource;
use App\Services\AlertIngestor;
use App\Support\AlertPayload;
use App\Support\IngestResult;
use App\Support\RawLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/v1/alerts (FR-1). Each alert is checked on its own: valid ones are stored,
 * invalid ones are refused with their index and field errors, and the refusal is logged.
 */
class AlertIngestController extends Controller
{
    public const MAX_BODY_BYTES = 1_048_576; // 1 MB

    public const MAX_ALERTS = 100;

    public function __construct(private AlertIngestor $ingestor) {}

    public function store(Request $request): JsonResponse
    {
        /** @var AlertSource $source */
        $source = $request->attributes->get('alert_source');

        if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            $this->ingestor->rejected(AlertChannel::Api, 413, 'too_large', ['source' => $source]);

            return response()->json(['message' => 'The request body is larger than 1 MB.'], 413);
        }

        // Decoded here rather than by the framework so that very large integers stay as
        // their digits instead of being rounded to floats (the raw log must not change values).
        $body = json_decode($request->getContent(), true, 64, JSON_BIGINT_AS_STRING);
        $alerts = is_array($body) ? ($body['alerts'] ?? null) : null;
        if (! is_array($alerts) || ! array_is_list($alerts) || $alerts === [] || count($alerts) > self::MAX_ALERTS) {
            $this->ingestor->rejected(AlertChannel::Api, 422, 'invalid_request', ['source' => $source]);

            return response()->json([
                'message' => 'Send {"alerts": [...]} with 1 to '.self::MAX_ALERTS.' alerts.',
                'accepted' => 0, 'duplicates' => 0, 'ids' => [], 'rejected' => [],
            ], 422);
        }

        $rows = [];
        $rejected = [];
        foreach ($alerts as $index => $item) {
            [$data, $errors] = is_array($item) && ! array_is_list($item)
                ? AlertPayload::check($item)
                : [null, ['alert' => 'Each alert must be a JSON object.']];

            // The raw log for this alert: the item as decoded from the request. If it cannot be
            // written back unchanged (e.g. 1e400 became INF), the alert is refused, never stored empty.
            $raw = $data === null ? null : RawLog::encode($item);
            if ($data !== null && $raw === null) {
                [$data, $errors] = [null, ['alert' => RawLog::CANNOT_KEEP]];
            }

            if ($data === null) {
                $rejected[] = ['index' => $index, 'errors' => $errors];

                continue;
            }

            $rows[] = ['data' => $data, 'raw' => $raw];
        }

        $result = $rows === [] ? new IngestResult : $this->ingestor->ingest($source, null, $rows, AlertChannel::Api);

        if ($rejected !== []) {
            $this->ingestor->rejected(AlertChannel::Api, 422, 'invalid_fields', [
                'source' => $source,
                'errors' => array_map(fn ($r) => ['item' => $r['index'], 'errors' => $r['errors']], $rejected),
            ]);
        }

        $anyTaken = $result->createdIds !== [] || $result->duplicates > 0;

        return response()->json([
            'accepted' => count($result->createdIds),
            'duplicates' => $result->duplicates,
            'ids' => $result->createdIds,
            'rejected' => $rejected,
        ], $anyTaken ? 201 : 422);
    }
}
