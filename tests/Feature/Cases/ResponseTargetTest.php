<?php

namespace Tests\Feature\Cases;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TargetUnit;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\ResponseTarget;
use App\Services\TargetCalculator;
use App\Support\AuditEvent;
use App\Support\CaseTargetProgress;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Response targets (FR-9, wireframe 13): acknowledgement and resolution targets by severity,
 * adjustable per client, with working days counted Monday to Friday (decision D-3).
 */
class ResponseTargetTest extends TestCase
{
    private function at(string $time): Carbon
    {
        return Carbon::parse($time, 'Asia/Kuala_Lumpur');
    }

    private function caseFor(AlertSeverity $severity, ?Client $client = null): IncidentCase
    {
        $incident = Incident::factory()->create(['severity' => $severity, 'client_id' => $client?->id]);

        return IncidentCase::factory()->forIncident($incident)->create();
    }

    /** @return array{0: string, 1: string} due times as "Y-m-d H:i" in MYT */
    private function due(IncidentCase $case, string $from): array
    {
        $due = app(TargetCalculator::class)->dueTimes($case, $this->at($from));

        return [
            $due['ack']->copy()->setTimezone('Asia/Kuala_Lumpur')->format('D Y-m-d H:i'),
            $due['resolve']->copy()->setTimezone('Asia/Kuala_Lumpur')->format('D Y-m-d H:i'),
        ];
    }

    private function defaultsPayload(array $overrides = [], string $reason = 'Contract review with Ardia Nexus'): array
    {
        $targets = [
            'critical' => ['ack_value' => 15, 'ack_unit' => 'minutes', 'resolve_value' => 4, 'resolve_unit' => 'hours'],
            'high' => ['ack_value' => 1, 'ack_unit' => 'hours', 'resolve_value' => 24, 'resolve_unit' => 'hours'],
            'medium' => ['ack_value' => 4, 'ack_unit' => 'hours', 'resolve_value' => 3, 'resolve_unit' => 'working_days'],
            'low' => ['ack_value' => 1, 'ack_unit' => 'working_days', 'resolve_value' => 7, 'resolve_unit' => 'working_days'],
        ];

        return ['targets' => array_replace_recursive($targets, $overrides), 'reason' => $reason];
    }

    public function test_due_times_per_severity_match_fr9(): void
    {
        // Tuesday 8 December 2026, 10:00 MYT.
        $from = '2026-12-08 10:00';

        $this->assertSame(['Tue 2026-12-08 10:15', 'Tue 2026-12-08 14:00'], $this->due($this->caseFor(AlertSeverity::Critical), $from));
        $this->assertSame(['Tue 2026-12-08 11:00', 'Wed 2026-12-09 10:00'], $this->due($this->caseFor(AlertSeverity::High), $from));
        $this->assertSame(['Tue 2026-12-08 14:00', 'Fri 2026-12-11 10:00'], $this->due($this->caseFor(AlertSeverity::Medium), $from));
        $this->assertSame(['Wed 2026-12-09 10:00', 'Thu 2026-12-17 10:00'], $this->due($this->caseFor(AlertSeverity::Low), $from));

        // The units come back too, so the case can keep them for the monitor's percentage.
        $due = app(TargetCalculator::class)->dueTimes($this->caseFor(AlertSeverity::Medium), $this->at($from));
        $this->assertSame(TargetUnit::Hours, $due['ack_unit']);
        $this->assertSame(TargetUnit::WorkingDays, $due['resolve_unit']);

        // A UTC "from" is read in MYT: 02:00 UTC is 10:00 MYT.
        $utc = app(TargetCalculator::class)->dueTimes($this->caseFor(AlertSeverity::Critical), Carbon::parse('2026-12-08 02:00', 'UTC'));
        $this->assertSame('2026-12-08 10:15', $utc['ack']->copy()->setTimezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i'));
    }

    public function test_working_days_skip_weekends(): void
    {
        // Review Focus 4: a Low case opened Friday 17:00 is due Monday 17:00, not Saturday.
        $low = $this->caseFor(AlertSeverity::Low);
        $this->assertSame(['Mon 2026-12-14 17:00', 'Tue 2026-12-22 17:00'], $this->due($low, '2026-12-11 17:00'));

        // Medium: 4 calendar hours to acknowledge (runs into Friday night), 3 working days to resolve.
        $this->assertSame(['Fri 2026-12-11 21:00', 'Wed 2026-12-16 17:00'], $this->due($this->caseFor(AlertSeverity::Medium), '2026-12-11 17:00'));

        // Opened on a weekend: working days count from Monday 00:00.
        $this->assertSame(['Tue 2026-12-15 00:00', 'Wed 2026-12-23 00:00'], $this->due($low, '2026-12-12 10:00'));
        $this->assertSame(['Tue 2026-12-15 00:00', 'Wed 2026-12-23 00:00'], $this->due($low, '2026-12-13 23:59'));

        // Calendar targets ignore weekends: a Critical case on Saturday is due on Saturday.
        $this->assertSame(['Sat 2026-12-12 10:15', 'Sat 2026-12-12 14:00'], $this->due($this->caseFor(AlertSeverity::Critical), '2026-12-12 10:00'));
    }

    public function test_client_override_wins(): void
    {
        $clientA = Client::factory()->create(['name' => 'Client A']);
        $clientB = Client::factory()->create(['name' => 'Client B']);
        $this->actingAsRole(Role::SuperAdmin);

        $this->post(route('targets.overrides.store'), [
            'client_id' => $clientB->id, 'severity' => 'critical',
            'ack_value' => 10, 'ack_unit' => 'minutes', 'resolve_value' => 2, 'resolve_unit' => 'hours',
            'reason' => 'Contract clause 7.2',
        ])->assertRedirect(route('targets.index'))->assertSessionHasNoErrors();

        $from = '2026-12-08 10:00';
        $this->assertSame(['Tue 2026-12-08 10:10', 'Tue 2026-12-08 12:00'], $this->due($this->caseFor(AlertSeverity::Critical, $clientB), $from));
        // Other clients, other severities and internal platform cases keep the defaults.
        $this->assertSame(['Tue 2026-12-08 10:15', 'Tue 2026-12-08 14:00'], $this->due($this->caseFor(AlertSeverity::Critical, $clientA), $from));
        $this->assertSame(['Tue 2026-12-08 11:00', 'Wed 2026-12-09 10:00'], $this->due($this->caseFor(AlertSeverity::High, $clientB), $from));
        $this->assertSame(['Tue 2026-12-08 10:15', 'Tue 2026-12-08 14:00'], $this->due($this->caseFor(AlertSeverity::Critical), $from));

        // Adding the same client and severity again replaces the override instead of failing.
        $this->post(route('targets.overrides.store'), [
            'client_id' => $clientB->id, 'severity' => 'critical',
            'ack_value' => 5, 'ack_unit' => 'minutes', 'resolve_value' => 1, 'resolve_unit' => 'hours',
            'reason' => 'Contract clause 7.2 amended',
        ])->assertRedirect(route('targets.index'));
        $this->assertSame(1, ResponseTarget::where('client_id', $clientB->id)->count());
        $this->assertSame(['Tue 2026-12-08 10:05', 'Tue 2026-12-08 11:00'], $this->due($this->caseFor(AlertSeverity::Critical, $clientB), $from));

        $this->get(route('targets.index'))->assertOk()
            ->assertSee('Per-client overrides (1)')
            ->assertSee('Client B')
            ->assertSee('Contract clause 7.2 amended');

        // Removing it needs a reason; then Client B is back on the default.
        $override = ResponseTarget::where('client_id', $clientB->id)->sole();
        $this->post(route('targets.overrides.remove', $override->id), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(1, ResponseTarget::where('client_id', $clientB->id)->count());

        $this->post(route('targets.overrides.remove', $override->id), ['reason' => 'Contract ended'])
            ->assertRedirect(route('targets.index'));
        $this->assertSame(0, ResponseTarget::where('client_id', $clientB->id)->count());
        $this->assertSame(['Tue 2026-12-08 10:15', 'Tue 2026-12-08 14:00'], $this->due($this->caseFor(AlertSeverity::Critical, $clientB), $from));

        $removed = ActivityLog::where('event', AuditEvent::TARGETS_UPDATED)->orderByDesc('id')->first();
        $this->assertSame($clientB->id, $removed->client_id);
        $this->assertSame('override_removed', $removed->properties['action']);
        $this->assertSame(['from' => '5 minutes', 'to' => 'default'], $removed->properties['changes']['Client B / critical']['ack']);
        $this->assertSame('Contract ended', $removed->properties['reason']);

        // Default rows cannot be "removed", and junk ids are refused.
        $default = ResponseTarget::whereNull('client_id')->first();
        $this->post(route('targets.overrides.remove', $default->id), ['reason' => 'Should not work'])->assertNotFound();
        $this->post(route('targets.overrides.remove', 'abc'), ['reason' => 'Should not work'])->assertForbidden();
        $this->assertSame(4, ResponseTarget::whereNull('client_id')->count());
    }

    public function test_only_super_admin_manages_targets(): void
    {
        $client = Client::factory()->create();

        $this->actingAsRole(Role::SuperAdmin);
        $this->get(route('targets.index'))->assertOk()
            ->assertSee('Response Targets')
            ->assertSee('Default targets by severity')
            ->assertSee('Working days = Monday to Friday')
            ->assertSee('Response-target monitor')
            ->assertSee('75% of target')
            ->assertSee('Every 1 minute')
            ->assertSee('Per-client overrides (0)')
            ->assertSee('Save targets')
            ->assertSee('Changes apply to new cases and are written to the audit log.')
            ->assertSee('Escalation is shown inside the system (dashboard highlight and banner). Email and Telegram notifications are excluded from this phase.')
            // The sidebar item lights up.
            ->assertSee('href="'.route('targets.index').'"', false)
            // Each default is a number plus a unit select, prefilled from the table.
            ->assertSee('name="targets[critical][ack_value]" type="number" min="1" max="1440" required', false)
            ->assertSee('name="targets[low][resolve_unit]"', false)
            ->assertSee('<option value="working_days" selected>working days</option>', false)
            ->assertDontSee('id="add-override"', false);

        $this->get(route('targets.index', ['add' => 1]))->assertOk()
            ->assertSee('id="add-override"', false)
            ->assertSee('name="client_id"', false)
            ->assertSee('name="ack_value"', false)
            ->assertSee('name="resolve_unit"', false);

        foreach ([Role::ItManager, Role::SocAnalyst, Role::Auditor, Role::ClientViewer] as $role) {
            $this->actingAsRole($role, $role === Role::ClientViewer ? [$client] : []);
            $this->get(route('targets.index'))->assertForbidden();
            $this->put(route('targets.update'), $this->defaultsPayload(['critical' => ['ack_value' => 30]]))->assertForbidden();
            $this->post(route('targets.overrides.store'), [
                'client_id' => $client->id, 'severity' => 'critical',
                'ack_value' => 10, 'ack_unit' => 'minutes', 'resolve_value' => 2, 'resolve_unit' => 'hours', 'reason' => 'Should not work',
            ])->assertForbidden();
            $this->post(route('targets.overrides.remove', 1), ['reason' => 'Should not work'])->assertForbidden();
        }

        $this->assertSame(15, ResponseTarget::whereNull('client_id')->where('severity', 'critical')->value('ack_value'));
        $this->assertSame(0, ResponseTarget::whereNotNull('client_id')->count());
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::TARGETS_UPDATED)->count());
    }

    public function test_target_change_logged_and_applies_to_new_cases_only(): void
    {
        $admin = $this->actingAsRole(Role::SuperAdmin);
        $client = Client::factory()->create();

        // An existing case keeps the due time it was given when it opened.
        $old = $this->caseFor(AlertSeverity::Critical);
        $old->forceFill(['ack_due_at' => $this->at('2026-12-08 10:15')])->save();

        // Bad input changes nothing.
        $bad = [
            'reason' => $this->defaultsPayload([], ''),
            'targets.critical.ack_value' => $this->defaultsPayload(['critical' => ['ack_value' => 0]]),
            'targets.high.ack_value' => $this->defaultsPayload(['high' => ['ack_value' => 721]]),
            'targets.low.resolve_value' => $this->defaultsPayload(['low' => ['resolve_value' => 31]]),
            'targets.medium.ack_unit' => $this->defaultsPayload(['medium' => ['ack_unit' => 'weeks']]),
            // Resolve sooner than acknowledge.
            'targets.critical.resolve_value' => $this->defaultsPayload(['critical' => ['ack_value' => 5, 'ack_unit' => 'hours']]),
        ];
        foreach ($bad as $field => $payload) {
            $this->put(route('targets.update'), $payload)->assertSessionHasErrors($field);
        }
        $this->put(route('targets.update'), ['reason' => 'Missing targets'])->assertSessionHasErrors('targets');
        $this->post(route('targets.overrides.store'), [
            'client_id' => $client->id, 'severity' => 'critical',
            'ack_value' => 10, 'ack_unit' => 'minutes', 'resolve_value' => 2, 'resolve_unit' => 'hours', 'reason' => '',
        ])->assertSessionHasErrors('reason');
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::TARGETS_UPDATED)->count());
        $this->assertSame(0, ResponseTarget::whereNotNull('client_id')->count());

        $this->put(route('targets.update'), $this->defaultsPayload([
            'critical' => ['ack_value' => 30],
            'medium' => ['resolve_value' => 2],
        ]))->assertRedirect(route('targets.index'))->assertSessionHas('status');

        $critical = ResponseTarget::whereNull('client_id')->where('severity', 'critical')->sole();
        $this->assertSame(30, $critical->ack_value);
        $this->assertSame($admin->id, $critical->updated_by);

        $log = ActivityLog::where('event', AuditEvent::TARGETS_UPDATED)->sole();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame('defaults_updated', $log->properties['action']);
        $this->assertSame([
            'critical' => ['ack' => ['from' => '15 minutes', 'to' => '30 minutes']],
            'medium' => ['resolve' => ['from' => '3 working days', 'to' => '2 working days']],
        ], $log->properties['changes']);
        $this->assertSame('Contract review with Ardia Nexus', $log->properties['reason']);

        // Saving the same values again changes and logs nothing.
        $this->put(route('targets.update'), $this->defaultsPayload([
            'critical' => ['ack_value' => 30],
            'medium' => ['resolve_value' => 2],
        ]))->assertRedirect(route('targets.index'));
        $this->assertSame(1, ActivityLog::where('event', AuditEvent::TARGETS_UPDATED)->count());

        // The open case is untouched; a new case gets the new target.
        $this->assertSame('2026-12-08 10:15', $old->fresh()->ack_due_at->setTimezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i'));
        $this->assertSame(['Tue 2026-12-08 10:30', 'Tue 2026-12-08 14:00'], $this->due($this->caseFor(AlertSeverity::Critical), '2026-12-08 10:00'));

        // Overrides are logged against their client.
        $this->post(route('targets.overrides.store'), [
            'client_id' => $client->id, 'severity' => 'medium',
            'ack_value' => 2, 'ack_unit' => 'hours', 'resolve_value' => 2, 'resolve_unit' => 'working_days',
            'reason' => 'Contract clause 4.1',
        ])->assertRedirect(route('targets.index'));
        $added = ActivityLog::where('event', AuditEvent::TARGETS_UPDATED)->orderByDesc('id')->first();
        $this->assertSame($client->id, $added->client_id);
        $this->assertSame('override_added', $added->properties['action']);
        $this->assertSame(['from' => 'default', 'to' => '2 hours'], $added->properties['changes'][$client->name.' / medium']['ack']);
        $this->assertSame('Contract clause 4.1', $added->properties['reason']);
    }

    public function test_used_percent(): void
    {
        $calc = app(TargetCalculator::class);

        // Calendar time: 3 of 4 hours used.
        $this->assertEqualsWithDelta(75.0, $calc->usedPercent($this->at('2026-12-08 10:00'), $this->at('2026-12-08 14:00'), $this->at('2026-12-08 13:00')), 0.01);
        $this->assertEqualsWithDelta(125.0, $calc->usedPercent($this->at('2026-12-08 10:00'), $this->at('2026-12-08 14:00'), $this->at('2026-12-08 15:00')), 0.01);
        $this->assertEqualsWithDelta(0.0, $calc->usedPercent($this->at('2026-12-08 10:00'), $this->at('2026-12-08 14:00'), $this->at('2026-12-08 09:00')), 0.01);

        // Working days: Friday 17:00 to Monday 17:00 holds 24 working hours; by Monday 11:00,
        // 7 h (Friday evening) + 11 h (Monday morning) = 18 h are used = 75%. The weekend is not counted.
        $fri = $this->at('2026-12-11 17:00');
        $mon = $this->at('2026-12-14 17:00');
        $this->assertEqualsWithDelta(75.0, $calc->usedPercent($fri, $mon, $this->at('2026-12-14 11:00'), TargetUnit::WorkingDays), 0.01);
        $this->assertEqualsWithDelta(29.17, $calc->usedPercent($fri, $mon, $this->at('2026-12-13 12:00'), TargetUnit::WorkingDays), 0.01);
        // The same span on calendar time: 66 of 72 hours.
        $this->assertEqualsWithDelta(91.67, $calc->usedPercent($fri, $mon, $this->at('2026-12-14 11:00')), 0.01);
    }

    public function test_working_day_target_reads_in_working_days_and_merged_cases_have_none(): void
    {
        $case = $this->caseFor(AlertSeverity::Low);
        $start = $this->at('2026-12-11 17:00'); // Friday
        $case->forceFill([
            'opened_at' => $start, 'timers_started_at' => $start,
            'ack_due_at' => $this->at('2026-12-14 17:00'), 'ack_unit' => TargetUnit::WorkingDays,
            'resolve_due_at' => $this->at('2026-12-21 17:00'), 'resolve_unit' => TargetUnit::WorkingDays,
            'acknowledged_at' => $this->at('2026-12-14 10:00'),
        ]);

        $this->assertSame('Met · 0.7 of 1 working day', CaseTargetProgress::for($case, $this->at('2026-12-14 11:00'))['ack']->state);

        $case->status = CaseStatus::Merged;
        $this->assertNull(CaseTargetProgress::for($case));
        $case->status = CaseStatus::Dismissed;
        $this->assertNull(CaseTargetProgress::for($case));
    }
}
