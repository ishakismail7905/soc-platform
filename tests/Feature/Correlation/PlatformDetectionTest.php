<?php

namespace Tests\Feature\Correlation;

use App\Enums\AlertChannel;
use App\Enums\AlertEventType;
use App\Enums\Role;
use App\Models\Alert;
use App\Models\Client;
use App\Models\User;
use App\Support\AuditEvent;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Decision D-5: the platform watches its own activity log for password spraying, 2FA guessing
 * (a leaked password) and IDOR probing, and raises them as internal alerts through the
 * SOC Platform source, like the Sprint 2 lockout alert.
 */
class PlatformDetectionTest extends TestCase
{
    private const IP = '203.0.113.45';

    /**
     * A different unknown email each time, from one address. The login rate limiter is keyed
     * by email + IP and the unknown-email lockout by email, so neither stops a spray.
     */
    private function spray(int $times, string $ip = self::IP, int $from = 1): void
    {
        foreach (range($from, $from + $times - 1) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->post('/login', ['email' => "guess{$i}@demo.test", 'password' => 'Typed-Secret-77'])
                ->assertSessionHasErrors('email');
        }
    }

    /** Right password, then $times wrong 2FA codes. */
    private function guessCodes(User $user, int $times): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/two-factor-challenge');

        foreach (range(1, $times) as $_) {
            $this->withServerVariables(['REMOTE_ADDR' => self::IP])
                ->post('/two-factor-challenge', ['code' => '000000'])
                ->assertSessionHasErrors('code');
        }
    }

    /** A Client Viewer opening another client's page $times times. */
    private function probe(User $viewer, Client $other, int $times): void
    {
        foreach (range(1, $times) as $_) {
            $this->actingAs($viewer)->withServerVariables(['REMOTE_ADDR' => self::IP])
                ->get(route('clients.show', $other->id))
                ->assertForbidden();
        }
    }

    private function assertInternal(Alert $alert): void
    {
        $this->assertSame('SOC Platform', $alert->source->name);
        $this->assertSame(AlertChannel::System, $alert->channel);
        $this->assertNull($alert->client_id);
        $this->assertSame('SOC platform', $alert->asset);
        $this->assertSame('web_application', $alert->asset_type->value);
        $this->assertSame(self::IP, $alert->source_ip);
    }

    public function test_ten_unknown_email_failures_from_one_ip_raise_one_alert(): void
    {
        $this->spray(12); // two more after the threshold: still one alert for this window

        $alert = Alert::sole();
        $this->assertInternal($alert);
        $this->assertSame(AlertEventType::AuthFailure, $alert->event_type);
        $this->assertSame('high', $alert->severity->value);
        $this->assertNull($alert->username);
        $this->assertStringStartsWith('password_spraying-'.self::IP.'-', $alert->external_id);

        // Counts only: a typed "email" may be a password typed into the wrong field.
        $this->assertStringNotContainsString('@demo.test', $alert->raw_payload);
        $this->assertStringNotContainsString('guess', $alert->raw_payload);
        $this->assertStringNotContainsString('Typed-Secret', $alert->raw_payload);
        $this->assertSame(10, json_decode($alert->raw_payload, true)['attempts']);
    }

    public function test_three_bad_2fa_codes_raise_one_alert(): void
    {
        $user = User::factory()->withRole(Role::SocAnalyst)->twoFactorConfirmed()->create(['email' => 'farah@demo.test']);

        $this->guessCodes($user, 4);

        $alert = Alert::sole();
        $this->assertInternal($alert);
        $this->assertSame(AlertEventType::AuthFailure, $alert->event_type);
        $this->assertSame('high', $alert->severity->value);
        $this->assertSame('farah@demo.test', $alert->username);
        $this->assertSame("two_factor_guessing-{$user->id}-", substr($alert->external_id, 0, strlen("two_factor_guessing-{$user->id}-")));
        $this->assertSame(3, json_decode($alert->raw_payload, true)['attempts']);
    }

    public function test_five_access_denied_raise_one_alert(): void
    {
        [$own, $other] = Client::factory()->count(2)->create();
        $viewer = User::factory()->withRole(Role::ClientViewer)->forClients($own)->twoFactorConfirmed()->create(['email' => 'viewer@demo.test']);

        $this->probe($viewer, $other, 6);

        $alert = Alert::sole();
        $this->assertInternal($alert);
        $this->assertSame(AlertEventType::PolicyViolation, $alert->event_type);
        $this->assertSame('medium', $alert->severity->value);
        $this->assertSame('viewer@demo.test', $alert->username);
        $this->assertStringStartsWith("idor_probing-{$viewer->id}-", $alert->external_id);
    }

    public function test_below_threshold_raises_nothing(): void
    {
        // 9 unknown emails, plus failures against a real account from the same address:
        // only unknown-email failures count as spraying.
        $this->spray(9);
        $real = User::factory()->withRole(Role::SocAnalyst)->create();
        foreach (range(1, 3) as $_) {
            $this->withServerVariables(['REMOTE_ADDR' => self::IP])
                ->post('/login', ['email' => $real->email, 'password' => 'wrong-password-1A']);
        }

        // 2 bad 2FA codes.
        $user = User::factory()->withRole(Role::SocAnalyst)->twoFactorConfirmed()->create();
        $this->guessCodes($user, 2);

        // 4 refused pages.
        [$own, $other] = Client::factory()->count(2)->create();
        $viewer = User::factory()->withRole(Role::ClientViewer)->forClients($own)->twoFactorConfirmed()->create();
        $this->probe($viewer, $other, 4);

        $this->assertSame(0, Alert::count());
    }

    public function test_attempts_older_than_the_window_do_not_count(): void
    {
        [$own, $other] = Client::factory()->count(2)->create();
        $viewer = User::factory()->withRole(Role::ClientViewer)->forClients($own)->twoFactorConfirmed()->create();

        $this->probe($viewer, $other, 4);
        $this->travel(6)->minutes();
        $this->probe($viewer, $other, 4);

        $this->assertSame(0, Alert::count());
    }

    public function test_detection_failure_never_breaks_the_request(): void
    {
        DB::table('alert_sources')->where('is_internal', true)->delete();

        $this->spray(10);

        $this->assertSame(0, Alert::count());
        $this->assertSame(10, DB::table('activity_logs')->where('event', AuditEvent::AUTH_FAILED)->count());
    }
}
