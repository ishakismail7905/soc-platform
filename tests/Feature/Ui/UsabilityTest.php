<?php

namespace Tests\Feature\Ui;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TargetFlag;
use App\Enums\TargetUnit;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\User;
use App\Support\AuditEvent;
use App\Support\AuditSubject;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** The usability review of December 2026: true target states, safe actions, errors by their field, keyboard use. */
class UsabilityTest extends TestCase
{
    private Client $clientA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clientA = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
    }

    // ---------- 1. Documents tell the truth about a target ----------

    public function test_print_and_report_show_a_breach_before_the_monitor_has_run(): void
    {
        $aiman = User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA)->twoFactorConfirmed()->create();
        $case = $this->makeCase(120, 60, 100, ['assigned_to' => $aiman->id, 'ack_flag' => TargetFlag::None, 'resolve_flag' => TargetFlag::None]);

        $this->actingAs($aiman)->get(route('cases.print', $case->id))->assertOk()
            ->assertSee('(Breached)')->assertDontSee('On track');

        $this->actingAsRole(Role::ItManager);
        $this->get(route('reports.index', ['type' => 'incident', 'case' => $case->reference()]))->assertOk()
            ->assertSeeInOrder(['Acknowledge</td>', 'Breached', 'Resolve</td>', 'Breached'], false)->assertDontSee('On track');
    }

    public function test_the_live_target_state_covers_every_stage(): void
    {
        $state = fn (IncidentCase $case) => [$case->liveAckFlag(), $case->liveResolveFlag()];

        $this->assertSame([TargetFlag::None, TargetFlag::None], $state($this->makeCase(10, 60, 600)));
        $this->assertSame([TargetFlag::Near, TargetFlag::None], $state($this->makeCase(50, 60, 600)));
        $this->assertSame([TargetFlag::Met, TargetFlag::Breached], $state($this->makeCase(120, 60, 100, ['acknowledged_at' => now()->subMinutes(100)])));
        $this->assertSame([TargetFlag::Breached, TargetFlag::Met], $state($this->makeCase(120, 60, 600, ['acknowledged_at' => now()->subMinutes(10), 'resolved_at' => now()])));
        // A dismissed case stopped its clocks, so time passing cannot breach it. No due time: no state.
        $this->assertSame([null, null], $state($this->makeCase(120, 60, 100, ['status' => CaseStatus::Dismissed])));
        $this->assertSame([null, null], $state($this->makeCase(120, 60, 100, ['ack_due_at' => null, 'resolve_due_at' => null])));
    }

    // ---------- 2. Idle sign-out warning ----------

    public function test_signed_in_pages_carry_the_idle_limit_and_the_warning(): void
    {
        config(['session.lifetime' => 15]);
        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('data-idle-seconds="900"', false)
            ->assertSee('data-extend-url="'.route('session.extend').'"', false)
            ->assertSee('Stay signed in');
    }

    public function test_only_a_signed_in_user_can_extend_a_session_and_only_by_post(): void
    {
        $this->postJson(route('session.extend'))->assertUnauthorized();

        $user = $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);
        $this->postJson(route('session.extend'))->assertNoContent();
        $this->get(route('session.extend'))->assertMethodNotAllowed();

        $user->forceFill(['is_active' => false])->save();
        $this->assertNotSame(204, $this->postJson(route('session.extend'))->getStatusCode());
    }

    // ---------- 3. Account actions ask first ----------

    public function test_account_actions_need_a_confirmation(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $user = User::factory()->withRole(Role::SocAnalyst)->twoFactorConfirmed()->create();
        $password = $user->password;

        foreach (['deactivate', 'reset-password', 'reset-two-factor'] as $action) {
            $this->from(route('admin.users.edit', $user))->post(route("admin.users.{$action}", $user))
                ->assertRedirect(route('admin.users.edit', $user))->assertSessionHasErrors('confirm');
        }

        $user->refresh();
        $this->assertTrue($user->is_active);
        $this->assertSame($password, $user->password);
        $this->assertNotNull($user->two_factor_confirmed_at);
        $this->assertSame(0, ActivityLog::whereIn('event', [AuditEvent::USER_DEACTIVATED, AuditEvent::USER_PASSWORD_RESET, AuditEvent::USER_2FA_RESET])->count());

        $page = $this->get(route('admin.users.edit', $user))->assertOk()->getContent();
        $this->assertSame(3, preg_match_all('/<input[^>]*type="checkbox"[^>]*name="confirm"[^>]*required/', $page));
    }

    // ---------- 5. Errors sit next to their field ----------

    public function test_an_error_is_shown_at_its_field_and_tied_to_it(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $page = $this->followingRedirects()->from(route('admin.clients.create'))
            ->post(route('admin.clients.store'), ['name' => '', 'code' => '!'])->assertOk()->getContent();

        foreach (['name' => 'name-error', 'code' => 'code-help code-error'] as $field => $describedBy) {
            $this->assertMatchesRegularExpression('/<input id="'.$field.'"[^>]*is-invalid[^>]*aria-describedby="'.$describedBy.'"/s', $page);
            $this->assertMatchesRegularExpression('/<div id="'.$field.'-error" class="invalid-feedback[^>]*>\s*\S/', $page);
        }
    }

    /** Two forms on this page have a "reason". Only the one that was sent shows the error. */
    public function test_response_targets_mark_only_the_form_that_was_sent(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $page = $this->followingRedirects()->from(route('targets.index', ['add' => 1]))
            ->post(route('targets.overrides.store'), ['client_id' => '', 'severity' => 'high'])->assertOk()->getContent();

        $this->assertStringContainsString('id="override-reason-error"', $page);
        $this->assertStringNotContainsString('id="reason-error"', $page);
    }

    public function test_target_errors_use_plain_words(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $this->followingRedirects()->from(route('targets.index'))
            ->put(route('targets.update'), ['targets' => ['critical' => ['ack_value' => 0, 'ack_unit' => 'minutes']]])->assertOk()
            ->assertSee('The Critical acknowledge time field must be at least 1.')
            ->assertDontSee('targets.critical.ack');
    }

    /** A field that can turn red must also say why, next to it. */
    public function test_every_field_with_an_error_state_has_its_message(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            $text = File::get((string) $file);
            $this->assertSame(substr_count($text, 'is-invalid'), substr_count($text, '<x-field-error '), $file->getRelativePathname());
        }
    }

    // ---------- 6. Most urgent case first ----------

    public function test_case_list_puts_the_most_urgent_target_first(): void
    {
        $resolved = $this->makeCase(5, 60, 600, ['status' => CaseStatus::Resolved, 'acknowledged_at' => now(), 'resolved_at' => now()]);
        $newest = $this->makeCase(10, 600, 6000);
        $noTarget = $this->makeCase(20, 60, 600, ['ack_due_at' => null, 'resolve_due_at' => null]);
        $breached = $this->makeCase(5000, 60, 6000);
        $working = $this->makeCase(300, 60, 400, ['status' => CaseStatus::InProgress, 'acknowledged_at' => now()->subMinutes(290)]);
        $low = $this->makeCase(40, 60, 600, ['severity' => AlertSeverity::Low]);
        $critical = $this->makeCase(40, 60, 600, ['severity' => AlertSeverity::Critical]);

        $this->actingAsRole(Role::ItManager);
        $listed = $this->get(route('cases.index'))->assertOk()->viewData('cases')->getCollection()->modelKeys();

        $this->assertSame([$breached->id, $critical->id, $low->id, $working->id, $newest->id, $noTarget->id, $resolved->id], $listed);
    }

    // ---------- 7. The escalation banner is short away from the dashboard ----------

    public function test_escalation_banner_is_one_line_outside_the_dashboard(): void
    {
        $critical = $this->makeCase(120, 60, 600, ['severity' => AlertSeverity::Critical, 'ack_flag' => TargetFlag::Breached]);
        $this->makeCase(50, 60, 600, ['ack_flag' => TargetFlag::Near]);
        $this->actingAsRole(Role::ItManager);

        $this->get(route('dashboard'))->assertOk()->assertSee('data-escalation-case', false)->assertSee($critical->reference());
        $this->get(route('alerts.index'))->assertOk()
            ->assertDontSee('data-escalation-case', false)
            ->assertSeeText('Escalated to you: 1 breached, 1 near target')
            ->assertSeeText('1 Critical, escalate to CEO')
            ->assertSee(route('cases.index', ['target' => 'attention']));
    }

    // ---------- 8. How old the numbers are ----------

    public function test_live_pages_say_when_they_were_loaded_and_can_be_refreshed(): void
    {
        $this->travelTo(now()->setTimezone('Asia/Kuala_Lumpur')->setTime(14, 52));
        $this->actingAsRole(Role::ItManager);
        $this->get(route('dashboard'))->assertOk()->assertSeeText('Updated 14:52 MYT');
        // Refresh keeps the filters.
        $this->get(route('alerts.index', ['severity' => 'high']))->assertOk()->assertSeeText('Updated 14:52 MYT')
            ->assertSee('href="'.route('alerts.index', ['severity' => 'high']).'" data-refresh', false);

        $this->actingAsRole(Role::SocAnalyst, [$this->clientA]);
        $this->get(route('dashboard'))->assertOk()->assertSeeText('Updated 14:52 MYT');
    }

    // ---------- 9, 11, 13, 14. Keyboard, icon, wording, table names ----------

    public function test_the_first_link_skips_to_the_content(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $page = $this->get(route('admin.users.index'))->assertOk()->assertSee('<main id="content" tabindex="-1"', false)->getContent();

        preg_match('/<a\b[^>]*href="([^"]*)"/', $page, $first);
        $this->assertSame('#content', $first[1]);
    }

    public function test_every_page_links_a_real_icon(): void
    {
        $this->assertGreaterThan(0, File::size(public_path('favicon.ico')));
        $this->assertGreaterThan(0, File::size(public_path('favicon.svg')));

        foreach (['layouts/app', 'layouts/guest', 'cases/print'] as $view) {
            $this->assertStringContainsString("@include('layouts.partials.icons')", File::get(resource_path("views/{$view}.blade.php")), $view);
        }
    }

    public function test_the_activity_log_names_records_the_way_the_screens_do(): void
    {
        $this->assertSame('CASE-28', AuditSubject::label((new IncidentCase)->getMorphClass(), 28));
        $this->assertSame('INC-4', AuditSubject::label((new Incident)->getMorphClass(), 4));
        $this->assertSame('User 7', AuditSubject::label(User::class, 7));
        $this->assertSame('Alert source 3', AuditSubject::label('App\\Models\\AlertSource', 3));
        $this->assertSame('—', AuditSubject::label(null, null));
    }

    public function test_one_spelling_and_one_word_for_signing_out(): void
    {
        foreach ([...File::allFiles(resource_path('views')), ...File::allFiles(app_path())] as $file) {
            $this->assertDoesNotMatchRegularExpression('/acknowledgment|>Log out</i', File::get((string) $file), $file->getRelativePathname());
        }
    }

    public function test_every_table_has_a_name(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            preg_match_all('/<table\b(?![^\n]*aria-label=)/', File::get((string) $file), $unnamed);
            $this->assertSame([], $unnamed[0], $file->getRelativePathname());
        }
    }

    /** A case opened $ago minutes ago whose targets fall due $ack and $resolve minutes after opening. */
    private function makeCase(int $ago, int $ack, int $resolve, array $attributes = []): IncidentCase
    {
        $opened = now()->startOfSecond()->subMinutes($ago);
        $severity = $attributes['severity'] ?? AlertSeverity::Medium;

        return IncidentCase::factory()
            ->forIncident(Incident::factory()->forClient($this->clientA)->create(['severity' => $severity]))
            ->create($attributes + [
                'severity' => $severity, 'opened_at' => $opened,
                'ack_due_at' => $opened->copy()->addMinutes($ack), 'ack_unit' => TargetUnit::Minutes,
                'resolve_due_at' => $opened->copy()->addMinutes($resolve), 'resolve_unit' => TargetUnit::Minutes,
            ]);
    }
}
