<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertChannel;
use App\Enums\AlertEventType;
use App\Enums\Role;
use App\Models\Alert;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * FR-11 "lockout after 5 fails (raised as a security alert)". Section 3.5.3.1: platform events
 * follow the same path as other alerts, under their own source.
 */
class LockoutAlertTest extends TestCase
{
    private function failFiveTimes(string $email): void
    {
        foreach (range(1, 5) as $_) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.66'])
                ->post('/login', ['email' => $email, 'password' => 'definitely-wrong-1A!']);
        }
    }

    public function test_five_failed_sign_ins_raise_one_internal_alert(): void
    {
        $user = User::factory()->withRole(Role::SocAnalyst)->create(['email' => 'hafiz@demo.test']);

        $this->failFiveTimes($user->email);

        $alert = Alert::sole();
        $this->assertSame('SOC Platform', $alert->source->name);
        $this->assertTrue($alert->source->is_internal);
        $this->assertSame(AlertChannel::System, $alert->channel);
        $this->assertSame(AlertEventType::AccountLockout, $alert->event_type);
        $this->assertNull($alert->client_id);
        $this->assertSame('hafiz@demo.test', $alert->username);
        $this->assertSame('203.0.113.66', $alert->source_ip);
        $this->assertSame('medium', $alert->severity->value);
        $this->assertSame('soc_analyst', json_decode($alert->raw_payload, true)['target_role']);
        $this->assertSame(hash('sha256', $alert->raw_payload), $alert->raw_hash);
    }

    public function test_it_manager_sees_the_lockout_alert_and_analyst_does_not(): void
    {
        $client = Client::factory()->create();
        $victim = User::factory()->withRole(Role::SocAnalyst)->forClients($client)->create();
        $this->failFiveTimes($victim->email);
        $alert = Alert::sole();

        $this->actingAsRole(Role::ItManager);
        $this->get(route('alerts.index'))->assertSee($alert->reference())->assertSee('Account locked');

        $this->actingAsRole(Role::SocAnalyst, [$client]);
        $this->get(route('alerts.index'))->assertDontSee($alert->reference());
        $this->get(route('alerts.show', $alert->id))->assertForbidden();
    }

    public function test_unknown_email_lockout_raises_no_alert(): void
    {
        $this->failFiveTimes('nobody@demo.test');

        $this->assertSame(0, Alert::count());
    }

    public function test_a_failing_lockout_alert_never_breaks_sign_in(): void
    {
        // Review I-1 / M-2: if raising the alert fails (here: internal source missing),
        // the user still gets the normal lockout message, not a server error.
        DB::table('alert_sources')->where('is_internal', true)->delete();
        $user = User::factory()->withRole(Role::SocAnalyst)->create();

        foreach (range(1, 4) as $_) {
            $this->post('/login', ['email' => $user->email, 'password' => 'definitely-wrong-1A!']);
        }
        $this->post('/login', ['email' => $user->email, 'password' => 'definitely-wrong-1A!'])
            ->assertSessionHasErrors(['email' => 'This account is locked. Contact your Super Admin.']);

        $this->assertNotNull($user->fresh()->locked_at);
    }
}
