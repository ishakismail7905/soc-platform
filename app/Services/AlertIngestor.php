<?php

namespace App\Services;

use App\Enums\AlertChannel;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Support\AuditEvent;
use App\Support\IngestResult;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The only way an alert is stored (FR-1, FR-2, NFR-3). Every channel calls this
 * after AlertPayload::check, so no door into the system has weaker rules than another.
 */
class AlertIngestor
{
    /** At most this many field errors go into one ALERT_REJECTED row. */
    private const MAX_LOGGED_ERRORS = 20;

    public function __construct(
        private ActivityLogger $logger,
        private WhitelistService $whitelist,
        private CorrelationEngine $engine,
    ) {}

    /**
     * Store checked alerts. The client never comes from the payload: from the source
     * for API, platform and simulator alerts; from the uploader's choice for files.
     *
     * @param  list<array{data: array, raw: string}>  $items
     */
    public function ingest(?AlertSource $source, ?Client $client, array $items, AlertChannel $channel): IngestResult
    {
        if ($source === null && $client === null) {
            throw new InvalidArgumentException('An alert needs a source or a client.');
        }

        $clientId = $source ? $source->client_id : $client->id;
        $result = new IngestResult;
        $seenInFile = [];

        DB::transaction(function () use ($source, $clientId, $items, $channel, $result, &$seenInFile) {
            foreach ($items as $item) {
                $data = $item['data'];
                $tool = $source?->name ?? $data['source_tool'];
                unset($data['source_tool']);

                if ($source === null && $this->isKnownUpload($clientId, $tool, $data['external_id'] ?? null, $seenInFile)) {
                    $result->duplicates++;

                    continue;
                }

                $alert = new Alert;
                $alert->forceFill($data + [
                    'client_id' => $clientId,
                    'alert_source_id' => $source?->id,
                    'key_prefix' => $channel === AlertChannel::Api ? $source?->key_prefix : null, // the key it came in with
                    'channel' => $channel,
                    'source_tool' => $tool,
                    'status' => 'new',
                    'received_at' => now(),
                    'raw_payload' => $item['raw'],
                    'raw_hash' => hash('sha256', $item['raw']),
                ]);

                // Decided once, here, and then locked by the database trigger: a later whitelist change
                // cannot rewrite why an alert was suppressed (FR-4, Section 3.5.3.1).
                if ($entry = $this->whitelist->match($alert)) {
                    $alert->forceFill(['status' => 'suppressed', 'whitelist_entry_id' => $entry->id]);
                }

                try {
                    // A savepoint per alert, so a duplicate does not undo the rest of the batch.
                    DB::transaction(fn () => $alert->save());
                    $result->createdIds[] = $alert->id;
                } catch (UniqueConstraintViolationException) {
                    $result->duplicates++; // the same source already sent this external_id
                }
            }
        });

        // After the commit, not inside it: inserting an alert takes a shared lock on its source row
        // (foreign key check), so updating that row inside the transaction let two parallel batches
        // from one source deadlock and lose a batch. A plain update afterwards cannot deadlock that way.
        if ($source && $result->createdIds !== []) {
            AlertSource::whereKey($source->id)->update(['last_seen_at' => now()]);
        }

        // Also after the commit, for the same reason: correlation locks the client row and updates incidents.
        $this->correlate($result->createdIds);

        return $result;
    }

    /**
     * Log a refused request, file or set of alerts (Section 3.5.3.1: "each rejection is logged").
     * Field names and rule messages only: the refused values themselves may be attacker
     * text, personal data or a secret pasted into the wrong field.
     *
     * @param  array{source?: ?AlertSource, client?: ?Client, filename?: string, sha256?: string,
     *     key_prefix?: ?string, attempts?: ?int, errors?: list<array{item?: int, row?: int, errors: array<string, string>}>}  $context
     */
    public function rejected(AlertChannel $channel, int $httpStatus, string $reason, array $context = []): void
    {
        $source = $context['source'] ?? null;

        $errors = [];
        foreach ($context['errors'] ?? [] as $entry) {
            foreach ($entry['errors'] as $field => $message) {
                $errors[] = array_filter([
                    'item' => $entry['item'] ?? null,
                    'row' => $entry['row'] ?? null,
                    'field' => $field,
                    'message' => $message,
                ], fn ($v) => $v !== null);
            }
        }

        $this->logger->log(AuditEvent::ALERT_REJECTED, null, array_filter([
            'client_id' => $source?->client_id ?? ($context['client'] ?? null)?->id,
            'channel' => $channel->value,
            'http' => $httpStatus,
            'reason' => $reason,
            'source_id' => $source?->id,
            'source' => $source?->name,
            'key_prefix' => $context['key_prefix'] ?? null,
            'attempts' => $context['attempts'] ?? null,
            'filename' => $context['filename'] ?? null,
            'sha256' => $context['sha256'] ?? null,
            'rejected' => count($context['errors'] ?? []) ?: null,
            'errors' => array_slice($errors, 0, self::MAX_LOGGED_ERRORS) ?: null,
        ], fn ($v) => $v !== null));
    }

    /**
     * Run the correlation engine for each new alert, oldest detected first, so groups build in the order
     * things happened. The alerts are already stored: if correlation fails for one, the error is reported,
     * that alert stays New in the triage queue for an analyst, and the request still succeeds.
     *
     * @param  list<int>  $ids
     */
    private function correlate(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $queue = Alert::whereIn('id', $ids)->where('status', 'new')
            ->orderBy('detected_at')->orderBy('id')->get(['id', 'client_id']);

        foreach ($queue as $alert) {
            try {
                $this->engine->process($alert);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Uploads have no source row, so their de-duplication is per client and source tool. */
    private function isKnownUpload(int $clientId, string $tool, ?string $externalId, array &$seen): bool
    {
        if ($externalId === null) {
            return false;
        }

        $key = $tool."\0".$externalId;
        if (isset($seen[$key])) {
            return true;
        }
        $seen[$key] = true;

        return Alert::where('client_id', $clientId)->whereNull('alert_source_id')
            ->where('source_tool', $tool)->where('external_id', $externalId)->exists();
    }
}
