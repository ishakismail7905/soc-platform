<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertChannel;
use App\Enums\Role;
use App\Events\ActivityLogged;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Models\User;
use App\Services\AlertIngestor;
use App\Services\AlertSourceService;
use App\Services\ClientAdminService;
use App\Support\AlertPayload;
use App\Support\IngestionErrorLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Minor findings of the Sprint 2 and 3 reviews, fixed in Sprint 6 (Plan 6 D-6). */
class DeferredFindingsTest extends TestCase
{
    private Client $client;

    private User $admin;

    private AlertSource $source;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->admin = User::factory()->withRole(Role::SuperAdmin)->create();
        [$this->source, $this->key] = $this->sources()->register(['name' => 'VPN-GW', 'client_id' => $this->client->id, 'type' => 'server_auth'], $this->admin);
    }

    /** Sprint 2 M-1: two requests that both loaded the source before either changed it. */
    public function test_a_revoked_source_cannot_get_a_new_key_from_a_stale_page(): void
    {
        $stale = AlertSource::find($this->source->id);
        $this->sources()->revoke($this->source, $this->admin);

        try {
            $this->sources()->rotateKey($stale, $this->admin);
            $this->fail('A revoked source got a new key');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(0, ActivityLog::where('event', 'SOURCE_KEY_ROTATED')->count());
    }

    public function test_double_rotation_logs_each_old_key_once(): void
    {
        $stale = AlertSource::find($this->source->id);
        $this->sources()->rotateKey($this->source, $this->admin);
        $this->sources()->rotateKey($stale, $this->admin);

        $logs = ActivityLog::where('event', 'SOURCE_KEY_ROTATED')->orderBy('id')->get();
        $this->assertSame($logs[0]->properties['key_prefix'], $logs[1]->properties['old_key_prefix']);
    }

    /** Sprint 2 M-3. */
    public function test_error_log_names_the_channel_and_the_limited_address(): void
    {
        app(AlertIngestor::class)->rejected(AlertChannel::System, 422, 'invalid_fields', ['source' => $this->source]);
        $this->assertSame('Platform event', IngestionErrorLog::lines('24h')[0]['channel']);

        app(AlertIngestor::class)->rejected(AlertChannel::Api, 429, 'rate_limited');
        $this->assertSame('IP address 127.0.0.1', IngestionErrorLog::lines('24h')[0]['where']);
    }

    /** Sprint 2 M-4: after a rotation the alert still shows the key it came in with. */
    public function test_alert_keeps_the_key_prefix_used_at_receipt(): void
    {
        $this->send($this->key)->assertCreated();
        $used = $this->source->key_prefix;
        $this->sources()->rotateKey($this->source, $this->admin);

        $alert = Alert::sole();
        $this->assertSame($used, $alert->key_prefix);
        $this->actingAsRole(Role::SuperAdmin);
        $this->get(route('alerts.show', $alert->id))->assertSee("API key anx_{$used}")->assertDontSee($this->source->fresh()->key_prefix);

        $this->expectException(QueryException::class); // received data, so locked like the rest
        DB::table('alerts')->where('id', $alert->id)->update(['key_prefix' => 'zzzzzzzz']);
    }

    /** Sprint 2 M-5: a flood of bad keys must not flood the hash-chained log, and the count stays visible. */
    public function test_refused_keys_are_logged_at_1_10_100(): void
    {
        for ($i = 1; $i <= 101; $i++) {
            $this->send('anx_'.str_pad((string) $i, 8, 'a').'_'.str_repeat('A', 40))->assertUnauthorized();
        }
        $this->assertSame([null, 10, 100], $this->refusals()->map(fn ($l) => $l->properties['attempts'] ?? null)->all());

        // Another address starts its own count, and so does a real (revoked) key behind the same address.
        $this->send('wrong', '198.51.100.7')->assertUnauthorized();
        $this->sources()->revoke($this->source, $this->admin);
        $this->send($this->key)->assertUnauthorized();
        $this->assertCount(5, $this->refusals());
        $this->assertSame($this->source->key_prefix, $this->refusals()->last()->properties['key_prefix']);

        $this->travel(61)->minutes();
        $this->send('wrong')->assertUnauthorized();
        $this->assertCount(6, $this->refusals());
        $this->assertStringContainsString('100 attempts', collect(IngestionErrorLog::lines('24h'))->pluck('reason')->join('|'));
    }

    /** Sprint 2 M-7. */
    public function test_upload_dedupe_has_an_index(): void
    {
        $this->assertContains(['client_id', 'source_tool', 'external_id'], array_column(Schema::getIndexes('alerts'), 'columns'));
    }

    /** Sprint 2 M-9: 120 requests a minute per address, before any key is checked. */
    public function test_ip_rate_limit_stops_key_guessing(): void
    {
        for ($i = 1; $i <= 120; $i++) {
            $this->send('wrong')->assertUnauthorized();
        }
        $this->send('wrong')->assertStatus(429);
        $this->send($this->key)->assertStatus(429); // not even a right key gets an answer
        $this->send($this->key, '198.51.100.7')->assertCreated();

        $limited = ActivityLog::where('event', 'ALERT_REJECTED')->get()->filter(fn ($l) => $l->properties['reason'] === 'rate_limited');
        $this->assertCount(1, $limited);
    }

    /**
     * Finding F-10: Laravel sorted the per-source limit before the key check, so all callers shared one
     * count and anyone without a key could stop every client's alerts.
     */
    public function test_one_caller_cannot_use_up_the_limit_of_others(): void
    {
        [, $otherKey] = $this->sources()->register(['name' => 'EDR', 'client_id' => $this->client->id, 'type' => 'ids'], $this->admin);

        for ($i = 1; $i <= 61; $i++) {
            $this->send('wrong', '198.51.100.7')->assertUnauthorized();
        }
        for ($i = 1; $i <= 60; $i++) {
            $this->send($this->key, '192.0.2.1')->assertCreated();
        }
        $this->send($this->key, '192.0.2.1')->assertStatus(429);
        $this->send($otherKey, '192.0.2.2')->assertCreated();
    }

    /** Sprint 3 F6: one attacker must not look like two because a tool writes the address differently. */
    #[DataProvider('spellings')]
    public function test_addresses_are_stored_in_one_spelling(string $sent, string $stored): void
    {
        [$data, $errors] = AlertPayload::check([
            'severity' => 'low', 'title' => 'x', 'event_type' => 'auth_failure', 'asset' => 'a',
            'detected_at' => now()->toIso8601String(), 'source_ip' => $sent, 'destination_ip' => $sent,
        ]);

        $this->assertSame([], $errors);
        $this->assertSame([$stored, $stored], [$data['source_ip'], $data['destination_ip']]);
    }

    public static function spellings(): array
    {
        return [
            ['::ffff:203.0.113.5', '203.0.113.5'],
            ['::FFFF:cb00:7105', '203.0.113.5'],
            ['2001:0DB8:0:0::1', '2001:db8::1'],
            ['203.0.113.5', '203.0.113.5'],
        ];
    }

    /** Sprint 3: the client row must be released before the log row is locked, or MySQL can deadlock. */
    public function test_client_changes_are_logged_after_the_client_row_is_released(): void
    {
        $base = DB::transactionLevel();
        $levels = [];
        Event::listen(ActivityLogged::class, function () use (&$levels) {
            $levels[] = DB::transactionLevel();
        });
        $service = app(ClientAdminService::class);

        $service->update($this->client, ['name' => 'Client A2', 'code' => 'CLA'], $this->admin);
        $service->setActive($this->client, false, $this->admin);
        $service->create(['name' => 'Client D', 'code' => 'CLD'], $this->admin);

        $this->assertSame([$base, $base, $base], $levels);
        $this->assertSame(['CLIENT_UPDATED', 'CLIENT_DEACTIVATED', 'CLIENT_CREATED'], ActivityLog::where('event', 'like', 'CLIENT_%')->orderBy('id')->pluck('event')->all());
    }

    private function refusals()
    {
        return ActivityLog::where('event', 'ALERT_REJECTED')->orderBy('id')->get()->filter(fn ($l) => $l->properties['reason'] === 'unknown_key')->values();
    }

    private function send(string $key, string $ip = '127.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withToken($key)->postJson('/api/v1/alerts', ['alerts' => [[
            'severity' => 'low', 'title' => 'Failed login', 'event_type' => 'auth_failure', 'asset' => 'vpn-gw-01',
            'detected_at' => now()->subMinute()->toIso8601String(),
        ]]]);
    }

    private function sources(): AlertSourceService
    {
        return app(AlertSourceService::class);
    }
}
