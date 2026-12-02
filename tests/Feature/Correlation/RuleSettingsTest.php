<?php

namespace Tests\Feature\Correlation;

use App\Enums\AlertSeverity;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\CorrelationRule;
use App\Models\WhitelistEntry;
use App\Support\AuditEvent;
use Tests\TestCase;

/**
 * Correlation Rules page (wireframe 08), FR-4 "Let admins tune rule thresholds and
 * whitelist safe IPs", Table 3.7 "Manage Correlation Rules and Whitelist" (Super Admin,
 * IT Manager). Every change needs a reason and is logged with its from/to values.
 */
class RuleSettingsTest extends TestCase
{
    private function rule(RuleCode $code): CorrelationRule
    {
        return CorrelationRule::where('code', $code->value)->firstOrFail();
    }

    public function test_only_super_admin_and_it_manager_can_change_rules(): void
    {
        $client = Client::factory()->create();

        foreach ([Role::SuperAdmin, Role::ItManager] as $role) {
            $this->actingAsRole($role);
            $this->get(route('rules.index'))->assertOk()
                ->assertSee('Correlation Rules')
                ->assertSee('Fixed system rules (not editable)')
                ->assertSee('Same source IP');
            $this->get(route('rules.whitelist'))->assertOk();
            $this->get(route('rules.history'))->assertOk();
        }

        foreach ([Role::SocAnalyst, Role::Auditor, Role::ClientViewer] as $role) {
            $this->actingAsRole($role, $role === Role::ClientViewer ? [$client] : []);
            $this->get(route('rules.index'))->assertForbidden();
            $this->get(route('rules.whitelist'))->assertForbidden();
            $this->get(route('rules.history'))->assertForbidden();
            $this->put(route('rules.update', 'R1'), ['threshold' => 9, 'window_minutes' => 15, 'reason' => 'Should not work'])
                ->assertForbidden();
            $this->post(route('rules.toggle', 'R1'), ['enabled' => '0', 'reason' => 'Should not work'])->assertForbidden();
            $this->post(route('rules.whitelist.store'), ['cidr' => '192.0.2.10', 'label' => 'X', 'reason' => 'Should not work'])
                ->assertForbidden();
        }

        $this->assertSame(2, $this->rule(RuleCode::R1)->threshold);
        $this->assertTrue($this->rule(RuleCode::R1)->enabled);
        $this->assertSame(0, WhitelistEntry::count());
    }

    public function test_rule_change_needs_a_reason_and_logs_from_to(): void
    {
        $manager = $this->actingAsRole(Role::ItManager);

        // Without a reason nothing changes.
        foreach (['', 'abc', str_repeat('x', 501)] as $bad) {
            $this->put(route('rules.update', 'R2'), [
                'threshold' => 6, 'window_minutes' => 10, 'escalate_to' => 'critical', 'reason' => $bad,
            ])->assertSessionHasErrors('reason');
        }
        $this->assertSame(5, $this->rule(RuleCode::R2)->threshold);
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::RULE_UPDATE)->count());

        $this->put(route('rules.update', 'R2'), [
            'threshold' => 6, 'window_minutes' => 5, 'escalate_to' => 'critical',
            'reason' => 'Tuning after false positives on Client B',
        ])->assertRedirect(route('rules.index'))->assertSessionHas('status');

        $r2 = $this->rule(RuleCode::R2);
        $this->assertSame(6, $r2->threshold);
        $this->assertSame(5, $r2->window_minutes);
        $this->assertSame(AlertSeverity::Critical, $r2->escalate_to);
        $this->assertSame($manager->id, $r2->updated_by);

        $log = ActivityLog::where('event', AuditEvent::RULE_UPDATE)->sole();
        $this->assertSame($manager->id, $log->user_id);
        $this->assertSame('R2', $log->properties['rule']);
        $this->assertSame(['from' => 5, 'to' => 6], $log->properties['threshold']);
        $this->assertSame(['from' => 'high', 'to' => 'critical'], $log->properties['escalate_to']);
        $this->assertArrayNotHasKey('window_minutes', $log->properties, 'Unchanged fields are not logged');
        $this->assertSame('Tuning after false positives on Client B', $log->properties['reason']);

        // Saving the same values again changes and logs nothing.
        $this->put(route('rules.update', 'R2'), [
            'threshold' => 6, 'window_minutes' => 5, 'escalate_to' => 'critical', 'reason' => 'Clicked save twice',
        ])->assertRedirect(route('rules.index'));
        $this->assertSame(1, ActivityLog::where('event', AuditEvent::RULE_UPDATE)->count());

        // Escalation only applies to R2; it is ignored for the others.
        $this->put(route('rules.update', 'R1'), [
            'threshold' => 3, 'window_minutes' => 20, 'escalate_to' => 'critical', 'reason' => 'Fewer noisy groups',
        ])->assertRedirect(route('rules.index'));
        $this->assertNull($this->rule(RuleCode::R1)->escalate_to);
        $r1log = ActivityLog::where('event', AuditEvent::RULE_UPDATE)->orderByDesc('id')->first();
        $this->assertSame(['from' => 15, 'to' => 20], $r1log->properties['window_minutes']);
        $this->assertArrayNotHasKey('escalate_to', $r1log->properties);

        // The edit form shows "Applies to: All clients" read-only (decision D-4).
        $this->get(route('rules.index', ['edit' => 'R2']))->assertOk()
            ->assertSee('Edit rule: R2 Brute force')
            ->assertSee('All clients')
            ->assertSee('Escalate to on success');
    }

    public function test_thresholds_are_bounded(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $reason = 'Checking the limits';

        $this->put(route('rules.update', 'R1'), ['threshold' => 1, 'window_minutes' => 15, 'reason' => $reason])
            ->assertSessionHasErrors('threshold');
        $this->put(route('rules.update', 'R1'), ['threshold' => 101, 'window_minutes' => 15, 'reason' => $reason])
            ->assertSessionHasErrors('threshold');
        $this->put(route('rules.update', 'R1'), ['threshold' => 2, 'window_minutes' => 0, 'reason' => $reason])
            ->assertSessionHasErrors('window_minutes');
        $this->put(route('rules.update', 'R1'), ['threshold' => 2, 'window_minutes' => 1441, 'reason' => $reason])
            ->assertSessionHasErrors('window_minutes');
        $this->put(route('rules.update', 'R1'), ['threshold' => 'ten', 'window_minutes' => 15, 'reason' => $reason])
            ->assertSessionHasErrors('threshold');

        // Brute force needs at least 3 failures; escalation is High or Critical only ("at least High", FR-5).
        $this->put(route('rules.update', 'R2'), ['threshold' => 2, 'window_minutes' => 5, 'escalate_to' => 'high', 'reason' => $reason])
            ->assertSessionHasErrors('threshold');
        $this->put(route('rules.update', 'R2'), ['threshold' => 5, 'window_minutes' => 5, 'escalate_to' => 'low', 'reason' => $reason])
            ->assertSessionHasErrors('escalate_to');
        $this->put(route('rules.update', 'R2'), ['threshold' => 5, 'window_minutes' => 5, 'reason' => $reason])
            ->assertSessionHasErrors('escalate_to');

        // Unknown rules do not exist.
        $this->put('/rules/R9', ['threshold' => 5, 'window_minutes' => 5, 'reason' => $reason])->assertNotFound();
        $this->put('/rules/AUTO', ['threshold' => 5, 'window_minutes' => 5, 'reason' => $reason])->assertNotFound();

        $this->assertSame([2, 15], [$this->rule(RuleCode::R1)->threshold, $this->rule(RuleCode::R1)->window_minutes]);
        $this->assertSame(5, $this->rule(RuleCode::R2)->threshold);

        // The edges themselves are allowed.
        $this->put(route('rules.update', 'R4'), ['threshold' => 100, 'window_minutes' => 1440, 'reason' => $reason])
            ->assertSessionHasNoErrors();
        $this->assertSame([100, 1440], [$this->rule(RuleCode::R4)->threshold, $this->rule(RuleCode::R4)->window_minutes]);
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::RULE_UPDATE)->where('properties->rule', '!=', 'R4')->count());
    }

    public function test_toggle_logs_rule_update(): void
    {
        $admin = $this->actingAsRole(Role::SuperAdmin);

        // The page works without JavaScript: a small form per rule, state always in words.
        $this->get(route('rules.index'))->assertOk()->assertSee('Turn off')->assertSee('On');

        $this->post(route('rules.toggle', 'R3'), ['enabled' => '0', 'reason' => ''])->assertSessionHasErrors('reason', null, 'toggle');
        $this->assertTrue($this->rule(RuleCode::R3)->enabled);

        $this->post(route('rules.toggle', 'R3'), ['enabled' => '0', 'reason' => 'Too noisy during migration'])
            ->assertRedirect(route('rules.index'));
        $this->assertFalse($this->rule(RuleCode::R3)->enabled);
        $this->assertSame($admin->id, $this->rule(RuleCode::R3)->updated_by);

        $log = ActivityLog::where('event', AuditEvent::RULE_UPDATE)->sole();
        $this->assertSame('R3', $log->properties['rule']);
        $this->assertSame(['from' => true, 'to' => false], $log->properties['enabled']);
        $this->assertSame('Too noisy during migration', $log->properties['reason']);

        $this->get(route('rules.index'))->assertSee('Turn on')->assertSee('Off');

        // A double-submitted "Turn off" does not switch it back on, and logs nothing.
        $this->post(route('rules.toggle', 'R3'), ['enabled' => '0', 'reason' => 'Clicked twice'])->assertRedirect();
        $this->assertFalse($this->rule(RuleCode::R3)->enabled);
        $this->assertSame(1, ActivityLog::where('event', AuditEvent::RULE_UPDATE)->count());

        $this->post(route('rules.toggle', 'R3'), ['enabled' => '1', 'reason' => 'Migration finished'])->assertRedirect();
        $this->assertTrue($this->rule(RuleCode::R3)->enabled);
        $this->assertSame(2, ActivityLog::where('event', AuditEvent::RULE_UPDATE)->count());

        // A GET never changes anything.
        $this->get('/rules/R3/toggle')->assertStatus(405);
    }

    public function test_whitelist_add_and_remove_from_the_page(): void
    {
        $manager = $this->actingAsRole(Role::ItManager);
        $clientB = Client::factory()->create(['name' => 'Client B', 'code' => 'CLB']);
        $inactive = Client::factory()->create(['is_active' => false]);

        $this->get(route('rules.whitelist'))->assertOk()
            ->assertSee('+ Add IP / CIDR')
            ->assertSee('Whitelisted alerts are stored with status Suppressed; no case is created.');

        // Validation: bad range, too broad, bad client, past expiry, missing label or reason.
        $valid = ['cidr' => '198.51.100.20', 'label' => 'Approved vuln. scanner', 'client_id' => $clientB->id,
            'expires_at' => now()->addMonth()->format('Y-m-d'), 'reason' => 'Quarterly scan agreed with Client B'];
        foreach ([
            'cidr' => ['cidr' => 'not-an-ip'],
            'cidr ' => ['cidr' => '10.0.0.0/8'],
            'client_id' => ['client_id' => 999999],
            'client_id ' => ['client_id' => $inactive->id],
            'expires_at' => ['expires_at' => now()->subDay()->format('Y-m-d')],
            'label' => ['label' => ''],
            'label ' => ['label' => str_repeat('x', 101)],
            'reason' => ['reason' => 'no'],
        ] as $field => $override) {
            $this->post(route('rules.whitelist.store'), array_merge($valid, $override))
                ->assertSessionHasErrors(trim($field));
        }
        $this->assertSame(0, WhitelistEntry::count());

        $this->post(route('rules.whitelist.store'), $valid)->assertRedirect(route('rules.whitelist'));
        $entry = WhitelistEntry::sole();
        $this->assertSame('198.51.100.20/32', $entry->cidr);
        $this->assertSame($clientB->id, $entry->client_id);
        $this->assertSame($manager->id, $entry->created_by);
        $added = ActivityLog::where('event', AuditEvent::WHITELIST_ADDED)->sole();
        $this->assertSame('Quarterly scan agreed with Client B', $added->properties['reason']);

        // Empty client = all clients; no expiry = never.
        $this->post(route('rules.whitelist.store'), ['cidr' => '192.0.2.0/28', 'label' => 'Office NAT', 'client_id' => '',
            'expires_at' => '', 'reason' => 'Our own office egress'])->assertSessionHasNoErrors();
        $all = WhitelistEntry::where('cidr', '192.0.2.0/28')->sole();
        $this->assertNull($all->client_id);
        $this->assertNull($all->expires_at);

        $this->get(route('rules.whitelist'))->assertOk()
            ->assertSee('198.51.100.20/32')->assertSee('Client B')->assertSee('Office NAT')->assertSee('Never');
        $this->get(route('rules.index'))->assertSee('Office NAT');

        // Removal needs a reason; then the entry is flagged, not deleted, and leaves the list.
        $this->post(route('rules.whitelist.remove', $entry->id), ['reason' => ''])->assertSessionHasErrors('reason', null, 'remove');
        $this->assertNull($entry->fresh()->removed_at);

        $this->post(route('rules.whitelist.remove', $entry->id), ['reason' => 'Scan contract ended'])
            ->assertRedirect(route('rules.whitelist'));
        $this->assertNotNull($entry->fresh()->removed_at);
        $this->assertSame($manager->id, $entry->fresh()->removed_by);
        $this->assertSame('Scan contract ended',
            ActivityLog::where('event', AuditEvent::WHITELIST_REMOVED)->sole()->properties['reason']);
        $this->get(route('rules.whitelist'))->assertSee('198.51.100.20/32 removed.'); // the one-time message
        $this->get(route('rules.whitelist'))->assertDontSee('198.51.100.20/32');

        // Unknown or malformed ids get the same 403.
        $this->post(route('rules.whitelist.remove', 999999), ['reason' => 'Does not exist'])->assertForbidden();
        $this->post('/rules/whitelist/abc/remove', ['reason' => 'Does not exist'])->assertForbidden();
    }

    public function test_history_tab_lists_rule_and_whitelist_changes(): void
    {
        $manager = $this->actingAsRole(Role::ItManager);

        $this->put(route('rules.update', 'R1'), ['threshold' => 4, 'window_minutes' => 15, 'reason' => 'Fewer two-alert groups']);
        $this->post(route('rules.whitelist.store'), ['cidr' => '203.0.113.9', 'label' => 'Uptime monitor', 'reason' => 'Monitoring probe']);
        $this->post(route('rules.whitelist.remove', WhitelistEntry::sole()->id), ['reason' => 'Monitor replaced']);

        $html = $this->get(route('rules.history'))->assertOk()
            ->assertSee($manager->name)
            ->assertSee('MYT')
            ->assertSee('Fewer two-alert groups')
            ->assertSee('Monitoring probe')
            ->assertSee('Monitor replaced')
            ->assertSee('203.0.113.9/32')
            ->assertSee('2 → 4')
            ->assertDontSee('LOGIN')
            ->getContent();

        // Newest first.
        $this->assertLessThan(strpos($html, 'Fewer two-alert groups'), strpos($html, 'Monitor replaced'));
    }

    public function test_sidebar_correlation_rules_enabled(): void
    {
        $this->actingAsRole(Role::ItManager);
        $html = $this->get(route('dashboard'))->getContent();

        $this->assertMatchesRegularExpression('#<a class="nav-link[^"]*"[^>]*href="'.preg_quote(route('rules.index'), '#').'">\s*Correlation Rules#', $html);
        $this->assertDoesNotMatchRegularExpression('/aria-disabled="true"[^>]*>\s*Correlation Rules/', $html);
    }
}
