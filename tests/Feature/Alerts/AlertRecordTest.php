<?php

namespace Tests\Feature\Alerts;

use App\Enums\Role;
use App\Models\Alert;
use App\Models\Client;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * FR-2 alert record, FR-14 client separation on alerts, NFR-3 raw log never changes.
 */
class AlertRecordTest extends TestCase
{
    private Client $clientA;

    private Client $clientB;

    /** @var array{a: Alert, b: Alert, internal: Alert} */
    private array $alerts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clientA = Client::factory()->create(['code' => 'CLA']);
        $this->clientB = Client::factory()->create(['code' => 'CLB']);

        $this->alerts = [
            'a' => Alert::factory()->forClient($this->clientA)->create(),
            'b' => Alert::factory()->forClient($this->clientB)->create(),
            'internal' => Alert::factory()->internal()->create(),
        ];
    }

    public function test_analyst_sees_only_alerts_of_assigned_clients(): void
    {
        $analyst = User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA)->create();

        $this->assertSame([$this->alerts['a']->id], Alert::visibleTo($analyst)->pluck('id')->all());
    }

    public function test_all_client_roles_see_every_alert_including_internal_ones(): void
    {
        foreach ([Role::SuperAdmin, Role::ItManager, Role::Auditor] as $role) {
            $user = User::factory()->withRole($role)->create();

            $this->assertCount(3, Alert::visibleTo($user)->get(), $role->value);
        }
    }

    public function test_user_without_role_sees_no_alerts(): void
    {
        $user = User::factory()->create(['role' => null]);

        $this->assertCount(0, Alert::visibleTo($user)->get());
    }

    public function test_raw_payload_cannot_be_changed(): void
    {
        $id = $this->alerts['a']->id;

        // Everything received or derived on arrival is locked; only status and severity may change (review I-5).
        $changes = [
            'raw_payload' => 'tampered', 'client_id' => $this->clientB->id, 'detected_at' => '2020-01-01 00:00:00',
            'source_ip' => '198.51.100.9', 'title' => 'Nothing to see', 'external_id' => 'reused', 'asset' => 'other-host',
            'event_type' => 'other', 'username' => 'someone', 'id' => 999999,
        ];
        foreach ($changes as $column => $value) {
            try {
                DB::table('alerts')->where('id', $id)->update([$column => $value]);
                $this->fail("Changing {$column} should have been refused by the database");
            } catch (QueryException $e) {
                $this->assertStringContainsString('alerts raw payload is immutable', $e->getMessage());
            }
        }

        $this->assertSame($this->alerts['a']->raw_payload, DB::table('alerts')->where('id', $id)->value('raw_payload'));
    }

    public function test_alerts_cannot_be_deleted(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('alerts are append-only');

        DB::table('alerts')->where('id', $this->alerts['a']->id)->delete();
    }

    public function test_status_and_severity_can_still_change(): void
    {
        // Sprint 3 triage changes these, so the guard must leave them alone.
        DB::table('alerts')->where('id', $this->alerts['a']->id)->update(['status' => 'suppressed', 'severity' => 'high']);

        $fresh = $this->alerts['a']->fresh();
        $this->assertSame('suppressed', $fresh->status);
        $this->assertSame('high', $fresh->severity->value);
    }

    public function test_security_fields_are_not_mass_assignable(): void
    {
        $alert = new Alert(['client_id' => 1, 'raw_payload' => 'x', 'channel' => 'api', 'source_tool' => 'x', 'title' => 'kept']);

        $this->assertNull($alert->client_id);
        $this->assertNull($alert->raw_payload);
        $this->assertNull($alert->getAttributes()['channel'] ?? null);
        $this->assertNull($alert->source_tool);
        $this->assertSame('kept', $alert->title);
    }

    public function test_reference_is_alr_prefixed_id(): void
    {
        $this->assertSame('ALR-'.$this->alerts['a']->id, $this->alerts['a']->reference());
    }
}
