<?php

namespace Tests\Feature\Cases;

use App\Enums\AlertSeverity;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Enums\TargetFlag;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\CaseService;
use App\Services\IncidentService;
use App\Support\AuditEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The response-target monitor (FR-9, Section 3.5.3.2): every minute it checks the open cases,
 * flags a target "near" at 75% and "breached" past due, logs each change once, and stops at
 * Resolved or Closed. IT Manager and Super Admin see the escalations in a banner (D-2).
 */
class TargetMonitorTest extends TestCase
{
    private Client $clientA;

    private User $nadia;

    private User $aiman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-10 14:00', 'Asia/Kuala_Lumpur')); // a Tuesday
        $this->clientA = Client::factory()->create(['code' => 'CLA', 'name' => 'Client A']);
        $this->nadia = User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create(['name' => 'Nadia K.']);
        $this->aiman = User::factory()->withRole(Role::SocAnalyst)->forClients($this->clientA)->twoFactorConfirmed()->create(['name' => 'Aiman R.']);
    }

    public function test_near_and_breach_flagged_once(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command, 'soc:check-targets'));
        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);

        $case = $this->openCase(AlertSeverity::High); // 1 hour to acknowledge, 24 hours to resolve

        $this->travel(30)->minutes();
        $this->artisan('soc:check-targets')->assertSuccessful();
        $this->assertSame(TargetFlag::None, $case->fresh()->ack_flag);
        $this->assertSame(0, ActivityLog::whereIn('event', [AuditEvent::TARGET_NEAR, AuditEvent::TARGET_BREACH])->count());

        $this->travel(16)->minutes(); // 46 of 60 minutes: 76%
        $this->artisan('soc:check-targets')->assertSuccessful();
        $this->artisan('soc:check-targets')->assertSuccessful();
        $case->refresh();
        $this->assertSame(TargetFlag::Near, $case->ack_flag);
        $this->assertSame(TargetFlag::None, $case->resolve_flag);

        $near = ActivityLog::where('event', AuditEvent::TARGET_NEAR)->sole();
        $this->assertSame($case->getMorphClass(), $near->subject_type);
        $this->assertSame($case->id, $near->subject_id);
        $this->assertSame($this->clientA->id, $near->client_id);
        $this->assertNull($near->user_id);
        $this->assertSame('acknowledgement', $near->properties['target']);
        $this->assertSame($case->reference(), $near->properties['case']);
        $this->assertSame(['from' => 'none', 'to' => 'near'], $near->properties['flag']);
        $this->assertSame(76, $near->properties['used_percent']);

        // The case list's "near" filter reads the flag the monitor set.
        $this->actingAs($this->nadia)->get(route('cases.index', ['target' => 'near']))->assertOk()->assertSee($case->reference());
        $this->get(route('cases.index', ['target' => 'breached']))->assertOk()->assertSee('No cases match these filters.');

        $this->travel(15)->minutes(); // past the hour
        $this->artisan('soc:check-targets')->assertSuccessful();
        $this->artisan('soc:check-targets')->assertSuccessful();
        $this->assertSame(TargetFlag::Breached, $case->fresh()->ack_flag);
        $breach = ActivityLog::where('event', AuditEvent::TARGET_BREACH)->sole();
        $this->assertSame(['from' => 'near', 'to' => 'breached'], $breach->properties['flag']);
        $this->assertFalse($breach->properties['escalate_to_ceo']);
        $this->assertSame(1, ActivityLog::where('event', AuditEvent::TARGET_NEAR)->count());

        // Acknowledged late: the acknowledgement stays breached, and the resolution target runs on.
        app(CaseService::class)->assign($case->fresh(), $this->aiman, $this->nadia);
        app(CaseService::class)->acknowledge($case->fresh(), $this->aiman);
        $this->travelTo($case->timerStart()->addHours(19)); // 79% of 24 hours
        $this->artisan('soc:check-targets')->assertSuccessful();
        $case->refresh();
        $this->assertSame(TargetFlag::Breached, $case->ack_flag);
        $this->assertSame(TargetFlag::Near, $case->resolve_flag);
        $this->assertSame('resolution', ActivityLog::where('event', AuditEvent::TARGET_NEAR)->latest('id')->first()->properties['target']);

        // A case straight past both stages logs one breach, not a near as well.
        $late = $this->openCase(AlertSeverity::Low);
        $this->travelTo($late->ack_due_at->copy()->addMinute());
        $this->artisan('soc:check-targets')->assertSuccessful();
        $this->assertSame(TargetFlag::Breached, $late->fresh()->ack_flag);
        $this->assertSame(0, ActivityLog::where('subject_id', $late->id)->where('event', AuditEvent::TARGET_NEAR)->count());
        $this->assertSame(1, ActivityLog::where('subject_id', $late->id)->where('event', AuditEvent::TARGET_BREACH)->count());

        $this->assertSame(0, $this->artisan('soc:audit-verify')->run());
    }

    public function test_stops_after_resolve(): void
    {
        $resolved = $this->resolvedCase(AlertSeverity::High);
        $closed = app(CaseService::class)->close($this->resolvedCase(AlertSeverity::Critical), $this->nadia)->fresh();

        // A case from before targets existed has no due times and is left alone.
        $old = IncidentCase::factory()->create(['opened_at' => now()->subDays(3), 'timers_started_at' => now()->subDays(3)]);

        $this->travel(3)->days();
        $this->artisan('soc:check-targets')->assertSuccessful();

        $this->assertSame(TargetFlag::Met, $resolved->fresh()->ack_flag);
        $this->assertSame(TargetFlag::Met, $resolved->fresh()->resolve_flag);
        $this->assertSame(TargetFlag::Met, $closed->fresh()->resolve_flag);
        $this->assertSame(TargetFlag::None, $old->fresh()->ack_flag);
        $this->assertSame(0, ActivityLog::whereIn('event', [AuditEvent::TARGET_NEAR, AuditEvent::TARGET_BREACH])->count());

        // Reopened: fresh targets with the flags cleared, so the monitor watches it again.
        app(CaseService::class)->reopen($closed->fresh(), $this->nadia);
        $this->travel(16)->minutes();
        $this->artisan('soc:check-targets')->assertSuccessful();
        $this->assertSame(TargetFlag::Breached, $closed->fresh()->ack_flag);
        $this->assertSame(1, ActivityLog::where('event', AuditEvent::TARGET_BREACH)->where('subject_id', $closed->id)->count());
    }

    public function test_banner_only_for_it_manager_and_super_admin(): void
    {
        $breached = $this->openCase(AlertSeverity::High);
        $this->travel(61)->minutes();
        $near = $this->openCase(AlertSeverity::High);
        $this->travel(46)->minutes();
        $this->artisan('soc:check-targets')->assertSuccessful();

        $this->actingAs($this->nadia)->get(route('dashboard'))->assertOk()
            ->assertSee('Escalated to you:')
            ->assertSeeText($breached->reference().' (High) acknowledgement target breached')
            ->assertSeeText($near->reference().' (High) 75% of acknowledgement target used')
            ->assertSee(route('cases.show', $breached->id))
            ->assertDontSee('more</', false);

        $this->actingAsRole(Role::SuperAdmin);
        $this->get(route('dashboard'))->assertOk()->assertSee('Escalated to you:')->assertSee($breached->reference());

        foreach ([Role::SocAnalyst, Role::Auditor] as $role) {
            $this->actingAsRole($role, [$this->clientA]);
            $this->get(route($role === Role::Auditor ? 'audit.index' : 'dashboard'))->assertOk()->assertDontSee('Escalated to you');
        }

        // At most five named, then a count of the rest.
        foreach (range(1, 6) as $i) {
            $this->openCase(AlertSeverity::Medium);
        }
        $this->travel(5)->days();
        $this->artisan('soc:check-targets')->assertSuccessful();
        $page = $this->actingAs($this->nadia)->get(route('dashboard'))->assertOk()->assertSee('+3 more');
        $this->assertSame(5, substr_count($page->getContent(), 'data-escalation-case'));
    }

    public function test_critical_breach_labelled_for_ceo(): void
    {
        $high = $this->openCase(AlertSeverity::High);
        $this->travel(50)->minutes();
        $this->artisan('soc:check-targets')->assertSuccessful();

        $this->actingAs($this->nadia)->get(route('dashboard'))->assertOk()
            ->assertSee($high->reference())
            ->assertDontSee('Escalate to CEO')
            ->assertDontSee('also flagged to the CEO');

        $critical = $this->openCase(AlertSeverity::Critical);
        $this->travel(16)->minutes();
        $this->artisan('soc:check-targets')->assertSuccessful();

        $this->assertTrue(ActivityLog::where('event', AuditEvent::TARGET_BREACH)->where('subject_id', $critical->id)->sole()->properties['escalate_to_ceo']);
        $this->get(route('dashboard'))->assertOk()
            ->assertSeeText($critical->reference().' (Critical) acknowledgement target breached')
            ->assertSee('Escalate to CEO')
            ->assertSee('Critical escalations are also flagged to the CEO.');
    }

    private function openCase(AlertSeverity $severity): IncidentCase
    {
        $service = app(IncidentService::class);

        return DB::transaction(function () use ($service, $severity) {
            $service->lockGroup($this->clientA->id);
            $alert = Alert::factory()->forClient($this->clientA)->create(['severity' => $severity, 'asset' => 'fs-02']);

            return $service->open(RuleCode::R1, 'Malware detected on file server', $this->clientA->id, collect([$alert]))->incidentCase;
        })->fresh();
    }

    private function resolvedCase(AlertSeverity $severity): IncidentCase
    {
        $service = app(CaseService::class);
        $case = $service->assign($this->openCase($severity), $this->aiman, $this->nadia);
        $case = $service->acknowledge($case->fresh(), $this->aiman);

        return $service->resolve($case->fresh(), [
            'root_cause' => 'Malware dropped through a phishing attachment',
            'resolution_summary' => 'Host isolated and cleaned',
            'lessons_learned' => 'Block macro attachments at the mail gateway',
        ], $this->aiman)->fresh();
    }
}
