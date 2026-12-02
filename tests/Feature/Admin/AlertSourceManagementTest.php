<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\AlertSource;
use App\Models\Client;
use App\Services\AlertSourceService;
use App\Support\AuditEvent;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Table 3.7 "Manage Alert Sources and API Keys" (Super Admin), wireframe 09.
 * FR-1: one key for one source. A key is shown once and only its hash is stored.
 */
class AlertSourceManagementTest extends TestCase
{
    private const KEY_PATTERN = '/anx_[a-z0-9]{8}_[A-Za-z0-9]{40}/';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['code' => 'CLA']);
    }

    private function register(string $name = 'VPN-GW'): array
    {
        $admin = $this->actingAsRole(Role::SuperAdmin);

        $page = $this->followingRedirects()->post(route('sources.store'), [
            'name' => $name, 'client_id' => $this->client->id, 'type' => 'server_auth',
        ])->assertOk();

        preg_match(self::KEY_PATTERN, $page->getContent(), $m);
        $this->assertNotEmpty($m, 'The new key should be shown once after registering');

        return [AlertSource::where('name', $name)->firstOrFail(), $m[0], $admin];
    }

    public function test_only_super_admin_can_open_sources(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $this->get(route('sources.index'))->assertOk()->assertSee('Alert Sources &amp; Ingestion', false);

        foreach ([Role::ItManager, Role::SocAnalyst, Role::Auditor, Role::ClientViewer] as $role) {
            $this->actingAsRole($role, $role === Role::ClientViewer ? [$this->client] : []);
            $this->get(route('sources.index'))->assertForbidden();
        }
    }

    public function test_registering_a_source_shows_the_key_once_and_stores_only_its_hash(): void
    {
        [$source, $key] = $this->register();

        $this->assertSame(hash('sha256', $key), DB::table('alert_sources')->where('id', $source->id)->value('key_hash'));
        $this->assertSame(substr($key, 4, 8), $source->key_prefix);
        $this->assertSame($this->client->id, $source->client_id);

        $row = json_encode(DB::table('alert_sources')->where('id', $source->id)->first());
        $this->assertStringNotContainsString(substr($key, 13), $row, 'The secret must not be stored');

        $this->get(route('sources.index'))->assertOk()
            ->assertDontSee($key)
            ->assertSee('anx_'.$source->key_prefix.'_••••');
    }

    public function test_source_needs_an_active_client_and_an_allowed_type(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $inactive = Client::factory()->create(['is_active' => false]);

        $this->post(route('sources.store'), ['name' => 'X', 'client_id' => 999999, 'type' => 'server_auth'])
            ->assertSessionHasErrors('client_id');
        $this->post(route('sources.store'), ['name' => 'X', 'client_id' => $inactive->id, 'type' => 'server_auth'])
            ->assertSessionHasErrors('client_id');
        $this->post(route('sources.store'), ['name' => 'X', 'client_id' => $this->client->id, 'type' => 'soc_platform'])
            ->assertSessionHasErrors('type');
        $this->post(route('sources.store'), ['name' => 'X', 'client_id' => $this->client->id, 'type' => 'shell'])
            ->assertSessionHasErrors('type');

        $this->assertSame(0, AlertSource::where('name', 'X')->count());
    }

    public function test_rotating_a_key_invalidates_the_old_one(): void
    {
        [$source, $old] = $this->register();
        $service = app(AlertSourceService::class);

        $page = $this->followingRedirects()->post(route('sources.rotate', $source), ['confirm' => 'yes'])->assertOk();
        preg_match(self::KEY_PATTERN, $page->getContent(), $m);
        $new = $m[0] ?? null;

        $this->assertNotNull($new);
        $this->assertNotSame($old, $new);
        $this->assertNull($service->findByKey($old));
        $this->assertTrue($service->findByKey($new)?->is($source));
    }

    public function test_revoked_source_cannot_be_rotated_or_found_by_key(): void
    {
        [$source, $key] = $this->register();

        $this->post(route('sources.revoke', $source), ['confirm' => 'yes'])->assertRedirect();
        $this->assertNotNull($source->fresh()->revoked_at);
        $this->assertNull(app(AlertSourceService::class)->findByKey($key));

        $this->post(route('sources.rotate', $source), ['confirm' => 'yes'])->assertForbidden();
        $this->post(route('sources.revoke', $source), ['confirm' => 'yes'])->assertForbidden();
    }

    public function test_internal_source_cannot_be_rotated_or_revoked(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $internal = AlertSource::where('is_internal', true)->firstOrFail();
        $before = $internal->only(['key_hash', 'revoked_at', 'key_prefix']);

        $this->post(route('sources.rotate', $internal), ['confirm' => 'yes'])->assertForbidden();
        $this->post(route('sources.revoke', $internal), ['confirm' => 'yes'])->assertForbidden();

        $this->assertSame($before, $internal->fresh()->only(['key_hash', 'revoked_at', 'key_prefix']));
    }

    public function test_source_actions_are_logged_without_the_key(): void
    {
        [$source, $key] = $this->register();
        $this->post(route('sources.rotate', $source), ['confirm' => 'yes']);
        $this->post(route('sources.revoke', $source), ['confirm' => 'yes']);

        foreach ([AuditEvent::SOURCE_REGISTERED, AuditEvent::SOURCE_KEY_ROTATED, AuditEvent::SOURCE_REVOKED] as $event) {
            $log = ActivityLog::where('event', $event)->sole();
            $this->assertSame($this->client->id, $log->client_id, $event);
            $this->assertArrayHasKey('key_prefix', $log->properties, $event);
        }

        $all = ActivityLog::pluck('properties')->map(fn ($p) => json_encode($p))->implode('|');
        $this->assertStringNotContainsString(substr($key, 13), $all);
    }

    public function test_demo_seeder_registers_the_wireframe_sources_once(): void
    {
        config(['soc.seed_password' => 'demo-seed-passphrase-2026']);

        app(DemoSeeder::class)->run();
        app(DemoSeeder::class)->run(); // running it twice changes nothing

        $seeded = AlertSource::where('is_internal', false)->with('client')->orderBy('name')->get()
            ->map(fn (AlertSource $s) => $s->name.'/'.$s->client->code)->all();

        $this->assertSame(['EDR-Console/CLC', 'Uptime-Mon/CLB', 'VPN-GW/CLA', 'WAF-01/CLC'], $seeded);
    }

    public function test_there_is_no_delete_route_for_sources(): void
    {
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'sources.')) {
                $this->assertNotContains('DELETE', $route->methods(), $route->getName());
                $checked++;
            }
        }

        $this->assertGreaterThan(0, $checked, 'No source routes found: the test would pass by accident');
    }

    public function test_rotate_and_revoke_need_an_explicit_confirmation(): void
    {
        // Review I-6: one mis-click must not break a live integration or revoke a key for ever.
        [$source, $key] = $this->register();

        $this->post(route('sources.rotate', $source))->assertSessionHasErrors('confirm');
        $this->post(route('sources.revoke', $source))->assertSessionHasErrors('confirm');

        $this->assertNull($source->fresh()->revoked_at);
        $this->assertTrue(app(AlertSourceService::class)->findByKey($key)?->is($source));
        $this->assertSame(0, ActivityLog::whereIn('event', [AuditEvent::SOURCE_KEY_ROTATED, AuditEvent::SOURCE_REVOKED])->count());
    }
}
