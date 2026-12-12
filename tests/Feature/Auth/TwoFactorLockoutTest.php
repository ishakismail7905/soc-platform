<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\Alert;
use App\Models\User;
use App\Support\AuditEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * FR-11 / FR-12, security review 12 Dec 2026: wrong 2FA codes lock the account like wrong passwords.
 * Without this, someone holding a stolen password could keep guessing 6-digit codes at the
 * rate limit (5 a minute) for as long as they liked. The count survives a new password sign-in,
 * because the attacker has the password and could otherwise reset it at will.
 */
class TwoFactorLockoutTest extends TestCase
{
    private const PASSWORD = 'Correct-Horse-9-Battery';

    private const LOCKED = 'This account is locked. Contact your Super Admin.';

    private function analyst(array $attributes = []): User
    {
        return User::factory()->withRole(Role::SocAnalyst)->twoFactorConfirmed()
            ->create(['password' => self::PASSWORD] + $attributes);
    }

    private function signIn(User $user): TestResponse
    {
        return $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD]);
    }

    /** A code that is never the current one: the right code with its first digit changed. */
    private function wrongCode(User $user): string
    {
        $code = $this->otp($user);

        return (($code[0] + 1) % 10).substr($code, 1);
    }

    private function otp(User $user): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($user->fresh()->two_factor_secret));
    }

    public function test_fifth_wrong_code_locks_the_account_and_raises_an_alert(): void
    {
        $user = $this->analyst();
        $this->signIn($user)->assertRedirect('/two-factor-challenge');

        foreach (range(1, 4) as $_) {
            $this->post('/two-factor-challenge', ['code' => $this->wrongCode($user)])->assertSessionHasErrors('code');
        }
        $this->assertNull($user->fresh()->locked_at);

        $this->post('/two-factor-challenge', ['code' => $this->wrongCode($user)]);

        $this->assertNotNull($user->fresh()->locked_at);
        $this->assertDatabaseHas('activity_logs', ['event' => AuditEvent::AUTH_LOCKOUT, 'subject_id' => $user->id]);
        $alert = Alert::where('event_type', 'account_lockout')->sole();
        $this->assertSame('Account locked after repeated wrong 2FA codes', $alert->title);
    }

    public function test_the_challenge_ends_once_locked_so_the_right_code_no_longer_works(): void
    {
        $user = $this->analyst(['failed_two_factor_attempts' => 4]);
        $this->signIn($user)->assertRedirect('/two-factor-challenge');
        $this->post('/two-factor-challenge', ['code' => $this->wrongCode($user)]);

        $this->post('/two-factor-challenge', ['code' => $this->otp($user)]);
        $this->assertGuest();

        $this->signIn($user)->assertSessionHasErrors(['email' => self::LOCKED]);
        $this->assertGuest();
    }

    public function test_a_new_password_sign_in_does_not_reset_the_count(): void
    {
        $user = $this->analyst();

        $this->signIn($user);
        foreach (range(1, 3) as $_) {
            $this->post('/two-factor-challenge', ['code' => $this->wrongCode($user)]);
        }
        $this->post('/logout');

        $this->signIn($user)->assertRedirect('/two-factor-challenge');
        $this->assertSame(3, $user->fresh()->failed_two_factor_attempts);
        $this->post('/two-factor-challenge', ['code' => $this->wrongCode($user)]);
        $this->post('/two-factor-challenge', ['code' => $this->wrongCode($user)]);

        $this->assertNotNull($user->fresh()->locked_at);
    }

    public function test_the_right_code_resets_the_count(): void
    {
        $user = $this->analyst(['failed_two_factor_attempts' => 3]);
        Cache::flush();

        $this->signIn($user);
        $this->post('/two-factor-challenge', ['code' => $this->otp($user)])->assertRedirect('/dashboard');

        $this->assertSame(0, $user->fresh()->failed_two_factor_attempts);
    }
}
