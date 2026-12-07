<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertChannel;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Services\AlertIngestor;
use App\Support\AlertPayload;
use App\Support\AuditEvent;
use Tests\TestCase;

/**
 * FR-1 (reject invalid alerts), FR-2 (record), NFR-3 (raw log unchanged),
 * Section 3.5.3.1 (MYT, standard severity, each rejection logged).
 */
class AlertIngestorTest extends TestCase
{
    private function item(array $overrides = []): array
    {
        return array_merge([
            'external_id' => 'evt-1',
            'severity' => 'medium',
            'title' => 'Failed SSH login',
            'event_type' => 'auth_failure',
            'asset' => 'app-srv-01',
            'source_ip' => '203.0.113.45',
            'destination_ip' => '192.0.2.10',
            'destination_port' => 22,
            'detected_at' => '2026-12-01T01:00:00Z',
        ], $overrides);
    }

    /** @return array{data: array, raw: string} */
    private function checked(array $item, bool $fromFile = false): array
    {
        [$data, $errors] = AlertPayload::check($item, $fromFile);
        $this->assertSame([], $errors);

        return ['data' => $data, 'raw' => json_encode($item)];
    }

    public function test_api_ingest_takes_client_and_tool_from_source_and_keeps_raw_text(): void
    {
        $source = AlertSource::factory()->create(['name' => 'VPN-GW']);
        $row = $this->checked($this->item(['client_id' => 999, 'source_tool' => 'Spoofed']));

        $result = app(AlertIngestor::class)->ingest($source, null, [$row], AlertChannel::Api);

        $alert = Alert::findOrFail($result->createdIds[0]);
        $this->assertSame($row['raw'], $alert->raw_payload);
        $this->assertSame(hash('sha256', $row['raw']), $alert->raw_hash);
        $this->assertSame($source->client_id, $alert->client_id);
        $this->assertSame($source->id, $alert->alert_source_id);
        $this->assertSame('VPN-GW', $alert->source_tool);
        $this->assertSame(AlertChannel::Api, $alert->channel);
        $this->assertSame('new', $alert->status);
    }

    public function test_upload_ingest_takes_client_from_argument_and_tool_from_row(): void
    {
        $client = Client::factory()->create();
        $row = $this->checked($this->item(['source_tool' => 'Firewall-01']), fromFile: true);

        $result = app(AlertIngestor::class)->ingest(null, $client, [$row], AlertChannel::Upload);

        $alert = Alert::findOrFail($result->createdIds[0]);
        $this->assertSame($client->id, $alert->client_id);
        $this->assertNull($alert->alert_source_id);
        $this->assertSame('Firewall-01', $alert->source_tool);
    }

    public function test_duplicate_external_id_is_skipped(): void
    {
        $ingestor = app(AlertIngestor::class);
        $source = AlertSource::factory()->create();
        $other = AlertSource::factory()->create();
        $row = $this->checked($this->item());

        $this->assertCount(1, $ingestor->ingest($source, null, [$row], AlertChannel::Api)->createdIds);
        $again = $ingestor->ingest($source, null, [$row, $row], AlertChannel::Api);
        $this->assertSame([], $again->createdIds);
        $this->assertSame(2, $again->duplicates);

        // The same ID from a different source is a different alert.
        $this->assertCount(1, $ingestor->ingest($other, null, [$row], AlertChannel::Api)->createdIds);

        // Uploads: per client and source tool.
        $client = Client::factory()->create();
        $fileRow = $this->checked($this->item(['source_tool' => 'Firewall-01']), fromFile: true);
        $this->assertCount(1, $ingestor->ingest(null, $client, [$fileRow, $fileRow], AlertChannel::Upload)->createdIds);
        $this->assertSame(1, $ingestor->ingest(null, $client, [$fileRow], AlertChannel::Upload)->duplicates);

        $this->assertSame(3, Alert::count());
    }

    public function test_detected_at_is_stored_in_myt_and_the_original_kept(): void
    {
        $result = app(AlertIngestor::class)->ingest(AlertSource::factory()->create(), null, [$this->checked($this->item())], AlertChannel::Api);

        $alert = Alert::findOrFail($result->createdIds[0]);
        $this->assertSame('2026-12-01 09:00:00', $alert->detected_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01T01:00:00Z', $alert->detected_at_reported);
    }

    public function test_severity_is_mapped_and_the_reported_value_kept(): void
    {
        foreach (['HIGH' => 'high', 'Warning' => 'medium', 'informational' => 'low', 'emergency' => 'critical'] as $sent => $standard) {
            [$data] = AlertPayload::check($this->item(['severity' => $sent]));
            $this->assertSame($standard, $data['severity'], $sent);
            $this->assertSame($sent, $data['severity_reported'], $sent);
        }
    }

    public function test_check_rejects_bad_values(): void
    {
        $bad = [
            'severity' => ['severity' => 'urgent'],
            'event_type' => ['event_type' => 'hack'],
            'source_ip' => ['source_ip' => '999.1.1.1'],
            'destination_port' => ['destination_port' => 70000],
            'title' => ['title' => str_repeat('x', 201)],
            'asset' => ['asset' => null],
            'detected_at' => ['detected_at' => now()->addDay()->toIso8601String()],
        ];

        foreach ($bad as $field => $override) {
            [$data, $errors] = AlertPayload::check($this->item($override));
            $this->assertNull($data, $field);
            $this->assertArrayHasKey($field, $errors, $field);
        }

        // Files must also say which tool the alert came from.
        [, $errors] = AlertPayload::check($this->item(), fromFile: true);
        $this->assertArrayHasKey('source_tool', $errors);
    }

    public function test_invalid_utf8_is_rejected(): void
    {
        [$data, $errors] = AlertPayload::check($this->item(['title' => "Login \xB1\x31"]));

        $this->assertNull($data);
        $this->assertArrayHasKey('title', $errors);
    }

    public function test_rejection_is_logged_without_the_rejected_values(): void
    {
        $source = AlertSource::factory()->create();
        [, $errors] = AlertPayload::check($this->item(['title' => str_repeat('SECRET-TITLE-', 20), 'severity' => 'urgent']));

        app(AlertIngestor::class)->rejected(AlertChannel::Api, 422, 'invalid_fields', [
            'source' => $source,
            'errors' => [['item' => 0, 'errors' => $errors]],
        ]);

        $log = ActivityLog::where('event', AuditEvent::ALERT_REJECTED)->sole();
        $this->assertSame($source->client_id, $log->client_id);
        $this->assertSame(422, $log->properties['http']);
        $this->assertSame('invalid_fields', $log->properties['reason']);
        $this->assertSame('api', $log->properties['channel']);
        $this->assertEqualsCanonicalizing(['title', 'severity'], array_column($log->properties['errors'], 'field'));

        $stored = json_encode($log->properties);
        $this->assertStringNotContainsString('SECRET-TITLE', $stored);
        $this->assertStringNotContainsString('urgent', $stored);
    }

    public function test_numbers_with_extreme_exponents_are_refused_quickly(): void
    {
        // Guard for the Laravel advisory on numeric validation (patched in 13.45): a source must not
        // be able to tie up the server with a port such as 1e100000000.
        $start = microtime(true);
        foreach (['1e1000', '1e1000000', '1e100000000', '-1e100000000'] as $port) {
            [$data, $errors] = AlertPayload::check($this->item(['destination_port' => $port]));
            $this->assertNull($data, $port);
            $this->assertArrayHasKey('destination_port', $errors, $port);
        }
        $this->assertLessThan(1.0, microtime(true) - $start);
    }
}
