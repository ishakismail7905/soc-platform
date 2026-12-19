<?php

namespace Tests\Feature\Api;

use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Models\User;
use App\Services\AlertSourceService;
use App\Support\AuditEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * FR-1 "Receive alerts through API (one key for one source) ... invalid alerts must be rejected",
 * NFR-1 "rate limiting on ... the API", Section 3.5.3.1 "each rejection is logged".
 */
class AlertIngestApiTest extends TestCase
{
    private Client $clientA;

    private Client $clientB;

    private AlertSource $source;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clientA = Client::factory()->create(['code' => 'CLA']);
        $this->clientB = Client::factory()->create(['code' => 'CLB']);
        $admin = User::factory()->withRole(Role::SuperAdmin)->create();

        [$this->source, $this->key] = app(AlertSourceService::class)->register(
            ['name' => 'VPN-GW', 'client_id' => $this->clientA->id, 'type' => 'server_auth'], $admin
        );
    }

    private function alert(array $overrides = []): array
    {
        static $n = 0;

        return array_merge([
            'external_id' => 'evt-'.++$n,
            'severity' => 'medium',
            'title' => 'Failed SSH login',
            'event_type' => 'auth_failure',
            'asset' => 'vpn-gw-01',
            'source_ip' => '203.0.113.45',
            'destination_ip' => '192.0.2.5',
            'detected_at' => now()->subMinute()->toIso8601String(),
        ], $overrides);
    }

    private function send(array $alerts, ?string $key = null): TestResponse
    {
        return $this->withToken($key ?? $this->key)->postJson('/api/v1/alerts', ['alerts' => $alerts]);
    }

    private function rejections(): Collection
    {
        return ActivityLog::where('event', AuditEvent::ALERT_REJECTED)->get();
    }

    public function test_valid_key_ingests_a_batch(): void
    {
        $this->send([$this->alert(), $this->alert(), $this->alert()])
            ->assertCreated()
            ->assertJson(['accepted' => 3, 'duplicates' => 0, 'rejected' => []]);

        $this->assertSame(3, Alert::where('client_id', $this->clientA->id)->where('channel', 'api')->count());
        $this->assertNotNull($this->source->fresh()->last_seen_at);
    }

    public function test_payload_cannot_choose_its_client(): void
    {
        $otherSource = AlertSource::factory()->create(['client_id' => $this->clientB->id]);

        $this->send([$this->alert(['client_id' => $this->clientB->id, 'alert_source_id' => $otherSource->id])])->assertCreated();

        $alert = Alert::sole();
        $this->assertSame($this->clientA->id, $alert->client_id);
        $this->assertSame($this->source->id, $alert->alert_source_id);
    }

    public function test_resending_an_external_id_is_not_stored_twice(): void
    {
        $alert = $this->alert();

        $this->send([$alert])->assertCreated()->assertJson(['accepted' => 1]);
        $this->send([$alert])->assertCreated()->assertJson(['accepted' => 0, 'duplicates' => 1]);

        $this->assertSame(1, Alert::count());
    }

    public function test_rotated_and_revoked_keys_get_the_same_401_as_unknown_keys(): void
    {
        $admin = User::factory()->withRole(Role::SuperAdmin)->create();
        $service = app(AlertSourceService::class);

        $rotatedKey = $this->key;
        $service->rotateKey($this->source, $admin);

        [$revokedSource, $revokedKey] = $service->register(['name' => 'Old', 'client_id' => $this->clientA->id, 'type' => 'ids'], $admin);
        $service->revoke($revokedSource, $admin);

        $madeUp = 'anx_abcdefgh_'.str_repeat('A', 40);

        $bodies = [];
        foreach ([$madeUp, $rotatedKey, $revokedKey, 'not-a-key'] as $key) {
            $response = $this->send([$this->alert()], $key)->assertUnauthorized();
            $bodies[] = $response->getContent();
        }
        $this->withHeaders(['Authorization' => ''])->postJson('/api/v1/alerts', ['alerts' => [$this->alert()]])->assertUnauthorized();

        $this->assertCount(1, array_unique($bodies), 'Every refused key must get the identical response');
        $this->assertSame(0, Alert::count());

        $logged = $this->rejections();
        // The first refusal from this address, and the revoked key, which has a count of its own.
        // The others are counted but not written one by one (M-5, see DeferredFindingsTest).
        $this->assertCount(2, $logged);
        $this->assertTrue($logged->every(fn ($l) => $l->properties['http'] === 401 && $l->properties['reason'] === 'unknown_key'));
        $this->assertStringNotContainsString(substr($revokedKey, 13), $logged->toJson());
    }

    public function test_a_deactivated_client_key_is_refused_until_the_client_is_reactivated(): void
    {
        $this->clientA->forceFill(['is_active' => false])->save();
        $this->send([$this->alert()])->assertUnauthorized();
        $this->assertSame(0, Alert::count());

        $this->clientA->forceFill(['is_active' => true])->save();
        $this->send([$this->alert()])->assertSuccessful();
    }

    public function test_invalid_items_are_rejected_and_valid_ones_kept(): void
    {
        $this->send([$this->alert(), $this->alert(['severity' => 'urgent']), $this->alert()])
            ->assertCreated()
            ->assertJson(['accepted' => 2])
            ->assertJsonPath('rejected.0.index', 1)
            ->assertJsonPath('rejected.0.errors.severity', 'The severity field must be one of low, medium, high, critical.');

        $this->assertSame(2, Alert::count());
        $log = $this->rejections()->sole();
        $this->assertSame('invalid_fields', $log->properties['reason']);
        $this->assertSame(422, $log->properties['http']);
        $this->assertSame($this->clientA->id, $log->client_id);
    }

    public function test_all_invalid_gives_422_and_saves_nothing(): void
    {
        $this->send([$this->alert(['asset' => '']), $this->alert(['event_type' => 'hack'])])
            ->assertUnprocessable()
            ->assertJson(['accepted' => 0])
            ->assertJsonCount(2, 'rejected');

        $this->assertSame(0, Alert::count());
        $this->assertCount(1, $this->rejections());
    }

    public function test_envelope_limits(): void
    {
        $this->withToken($this->key)->postJson('/api/v1/alerts', ['something' => 'else'])->assertUnprocessable();
        $this->send([])->assertUnprocessable();
        $this->send(array_map(fn () => $this->alert(), range(1, 101)))->assertUnprocessable();

        $big = $this->alert(['description' => str_repeat('x', 1_100_000)]);
        $this->send([$big])->assertStatus(413);

        $this->assertSame(0, Alert::count());
        $this->assertSame([422, 422, 422, 413], $this->rejections()->map(fn ($l) => $l->properties['http'])->all());
    }

    public function test_source_rate_limit_returns_429_and_is_logged_once(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->send([$this->alert()])->assertCreated();
        }
        for ($i = 61; $i <= 70; $i++) {
            $this->send([$this->alert()])->assertStatus(429);
        }

        $this->assertSame(60, Alert::count());
        $limited = $this->rejections()->filter(fn ($l) => $l->properties['reason'] === 'rate_limited');
        $this->assertCount(1, $limited);
        $this->assertSame(429, $limited->first()->properties['http']);
    }

    public function test_api_has_no_session_or_csrf(): void
    {
        $response = $this->send([$this->alert()])->assertCreated();
        $this->assertEmpty($response->headers->getCookies(), 'The API must not start a session');

        $route = Route::getRoutes()->getByName('api.alerts.store');
        $this->assertNotContains('web', $route->gatherMiddleware());
        $this->assertContains('source.key', $route->gatherMiddleware());
    }

    public function test_numeric_or_non_iso_dates_are_rejected_and_reported_values_cannot_be_supplied(): void
    {
        // Review I-2: a JSON number passed the date rule and was stored as a 1970 timestamp.
        $this->send([$this->alert(['detected_at' => 20261201, 'detected_at_reported' => 'FORGED'])])
            ->assertUnprocessable()->assertJsonPath('rejected.0.errors.detected_at', fn ($m) => str_contains($m, 'ISO 8601'));

        // Review I-7: 8/11/2026 means 8 November here but PHP reads it as 11 August.
        $this->send([$this->alert(['detected_at' => '8/11/2026 14:21'])])->assertUnprocessable();

        // A source cannot write the "as reported" columns itself; they are always derived.
        $this->send([$this->alert(['detected_at' => '2026-11-08T06:29:57Z', 'severity' => 'Warning', 'severity_reported' => 'FORGED', 'detected_at_reported' => 'FORGED'])])
            ->assertCreated();
        $alert = Alert::sole();
        $this->assertSame('Warning', $alert->severity_reported);
        $this->assertSame('2026-11-08T06:29:57Z', $alert->detected_at_reported);
    }

    public function test_an_alert_that_cannot_be_kept_unchanged_is_rejected_not_stored_empty(): void
    {
        // Review I-3: 1e400 decodes to INF, which cannot be re-encoded, so the raw log came out empty.
        $good = json_encode($this->alert());
        $bad = substr(json_encode($this->alert()), 0, -1).',"x":1e400}';
        $body = '{"alerts":['.$good.','.$bad.']}';

        $this->call('POST', '/api/v1/alerts', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->key, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $body)->assertCreated()->assertJson(['accepted' => 1])->assertJsonPath('rejected.0.index', 1);

        $this->assertSame(0, Alert::where('raw_payload', '')->count());
        $this->assertNotSame(hash('sha256', ''), Alert::sole()->raw_hash);
    }

    public function test_large_integers_are_kept_as_written(): void
    {
        $body = '{"alerts":['.substr(json_encode($this->alert()), 0, -1).',"session":123456789012345678901234567890}]}';

        $this->call('POST', '/api/v1/alerts', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->key, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $body)->assertCreated();

        $this->assertStringContainsString('123456789012345678901234567890', Alert::sole()->raw_payload);
    }
}
