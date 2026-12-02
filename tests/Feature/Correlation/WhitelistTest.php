<?php

namespace Tests\Feature\Correlation;

use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Client;
use App\Models\User;
use App\Models\WhitelistEntry;
use App\Services\WhitelistService;
use App\Support\AuditEvent;
use App\Support\IpRange;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * IP whitelist (FR-4, Section 3.5.3.1): matching, client scope, expiry,
 * refusal of ranges broad enough to silence everything, and audit logging.
 */
class WhitelistTest extends TestCase
{
    private function service(): WhitelistService
    {
        return app(WhitelistService::class);
    }

    private function manager(): User
    {
        return User::factory()->withRole(Role::ItManager)->twoFactorConfirmed()->create();
    }

    public function test_ip_range_matching(): void
    {
        // IPv4 single host (with and without /32).
        $this->assertTrue(IpRange::contains('198.51.100.7/32', '198.51.100.7'));
        $this->assertTrue(IpRange::contains('198.51.100.7', '198.51.100.7'));
        $this->assertFalse(IpRange::contains('198.51.100.7/32', '198.51.100.8'));

        // /24 edges.
        $this->assertTrue(IpRange::contains('203.0.113.0/24', '203.0.113.0'));
        $this->assertTrue(IpRange::contains('203.0.113.0/24', '203.0.113.255'));
        $this->assertFalse(IpRange::contains('203.0.113.0/24', '203.0.114.0'));
        $this->assertFalse(IpRange::contains('203.0.113.0/24', '203.0.112.255'));

        // /28 edges: 192.0.2.16 to 192.0.2.31.
        $this->assertFalse(IpRange::contains('192.0.2.16/28', '192.0.2.15'));
        $this->assertTrue(IpRange::contains('192.0.2.16/28', '192.0.2.16'));
        $this->assertTrue(IpRange::contains('192.0.2.16/28', '192.0.2.31'));
        $this->assertFalse(IpRange::contains('192.0.2.16/28', '192.0.2.32'));

        // IPv6 /64 (2001:db8::/32 is the IPv6 documentation range, RFC 3849).
        $this->assertTrue(IpRange::contains('2001:db8:1:2::/64', '2001:db8:1:2:ffff:ffff:ffff:ffff'));
        $this->assertTrue(IpRange::contains('2001:db8:1:2::/64', '2001:0db8:0001:0002::1'));
        $this->assertFalse(IpRange::contains('2001:db8:1:2::/64', '2001:db8:1:3::1'));

        // IPv4 and IPv6 never match each other.
        $this->assertFalse(IpRange::contains('2001:db8::/48', '192.0.2.1'));
        $this->assertFalse(IpRange::contains('192.0.2.0/24', '2001:db8::1'));

        // Invalid input never matches and never throws.
        foreach (['', 'not-an-ip', '192.0.2.0/33', '192.0.2.0/', '192.0.2.0/-1', '192.0.2.0/ 24',
            '192.0.2.256', '2001:db8::/129', '192.0.2.0/24/8', '192.0.2.0/0x18'] as $bad) {
            $this->assertNull(IpRange::parse($bad), $bad);
            $this->assertFalse(IpRange::contains($bad, '192.0.2.1'), $bad);
        }
        $this->assertFalse(IpRange::contains('192.0.2.0/24', 'garbage'));
        $this->assertFalse(IpRange::contains('192.0.2.0/24', ''));

        $this->assertSame(32, IpRange::prefixLength('198.51.100.7'));
        $this->assertSame(128, IpRange::prefixLength('2001:db8::1'));
        $this->assertSame(28, IpRange::prefixLength('192.0.2.16/28'));
    }

    public function test_entry_for_all_clients_and_for_one_client(): void
    {
        $clientA = Client::factory()->create(['code' => 'CLA']);
        $clientB = Client::factory()->create(['code' => 'CLB']);
        $actor = $this->manager();

        $all = $this->service()->add(['cidr' => '198.51.100.10', 'label' => 'Shared scanner', 'client_id' => null], $actor);
        $onlyA = $this->service()->add(['cidr' => '203.0.113.0/24', 'label' => 'Client A office', 'client_id' => $clientA->id], $actor);

        $scanA = Alert::factory()->forClient($clientA)->create(['source_ip' => '198.51.100.10']);
        $scanB = Alert::factory()->forClient($clientB)->create(['source_ip' => '198.51.100.10']);
        $officeA = Alert::factory()->forClient($clientA)->create(['source_ip' => '203.0.113.44']);
        $officeB = Alert::factory()->forClient($clientB)->create(['source_ip' => '203.0.113.44']);
        $other = Alert::factory()->forClient($clientA)->create(['source_ip' => '192.0.2.9']);
        $noIp = Alert::factory()->forClient($clientA)->create(['source_ip' => null]);

        $this->assertTrue($this->service()->match($scanA)?->is($all));
        $this->assertTrue($this->service()->match($scanB)?->is($all));
        $this->assertTrue($this->service()->match($officeA)?->is($onlyA));
        $this->assertNull($this->service()->match($officeB), "Client A's entry must not suppress Client B's alerts");
        $this->assertNull($this->service()->match($other));
        $this->assertNull($this->service()->match($noIp));

        // A client-specific entry wins over an all-clients one covering the same address.
        $specific = $this->service()->add(['cidr' => '198.51.100.10/32', 'label' => 'Client A scanner', 'client_id' => $clientA->id], $actor);
        $this->assertTrue($this->service()->match($scanA->fresh())?->is($specific));
        $this->assertTrue($this->service()->match($scanB->fresh())?->is($all));

        // Platform alerts (no client) are the SOC's own detections and are never suppressed.
        $internal = Alert::factory()->internal()->create(['source_ip' => '198.51.100.10']);
        $this->assertNull($this->service()->match($internal));
    }

    public function test_whitelist_refuses_broad_ranges_and_expired_entries_stop_working(): void
    {
        $client = Client::factory()->create();
        $actor = $this->manager();

        foreach (['0.0.0.0/0', '::/0', '192.0.0.0/15', '10.0.0.0/8', '2001:db8::/47', '2001::/16', 'nonsense', '192.0.2.0/33'] as $cidr) {
            try {
                $this->service()->add(['cidr' => $cidr, 'label' => 'Too broad', 'client_id' => $client->id], $actor);
                $this->fail("$cidr should have been refused");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('cidr', $e->errors(), $cidr);
            }
        }
        $this->assertSame(0, WhitelistEntry::count());
        $this->assertSame(0, ActivityLog::where('event', AuditEvent::WHITELIST_ADDED)->count());

        // The narrowest allowed ranges are accepted.
        $this->service()->add(['cidr' => '198.51.0.0/16', 'label' => 'Edge v4', 'client_id' => $client->id], $actor);
        $this->service()->add(['cidr' => '2001:db8:1::/48', 'label' => 'Edge v6', 'client_id' => $client->id], $actor);
        $this->assertSame(2, WhitelistEntry::count());

        // An entry works until its expiry, then stops suppressing.
        WhitelistEntry::query()->delete();
        $this->travelTo(now()->startOfMinute());
        $entry = $this->service()->add([
            'cidr' => '203.0.113.5', 'label' => 'Pen test window', 'client_id' => $client->id,
            'expires_at' => now()->addHour(),
        ], $actor);
        $alert = Alert::factory()->forClient($client)->create(['source_ip' => '203.0.113.5']);

        $this->assertTrue($this->service()->match($alert)?->is($entry));
        $this->travel(59)->minutes();
        $this->assertNotNull($this->service()->match($alert));
        $this->travel(2)->minutes();
        $this->assertNull($this->service()->match($alert), 'An expired entry must stop suppressing');
    }

    public function test_add_and_remove_are_logged_with_reason(): void
    {
        $client = Client::factory()->create();
        $actor = $this->manager();

        $entry = $this->service()->add([
            'cidr' => '192.0.2.77/32', 'label' => 'Backup server', 'client_id' => $client->id,
        ], $actor);

        $this->assertSame($actor->id, $entry->created_by);
        $this->assertSame($client->id, $entry->client_id);
        $added = ActivityLog::where('event', AuditEvent::WHITELIST_ADDED)->sole();
        $this->assertSame($actor->id, $added->user_id);
        $this->assertSame($client->id, $added->client_id);
        $this->assertSame($entry->id, $added->subject_id);
        $this->assertSame('192.0.2.77/32', $added->properties['cidr']);
        $this->assertSame('Backup server', $added->properties['label']);

        // Removal needs a reason of 5 to 500 characters.
        foreach (['', '  no ', str_repeat('x', 501)] as $bad) {
            try {
                $this->service()->remove($entry, $bad, $actor);
                $this->fail('A removal without a proper reason should have been refused');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('reason', $e->errors());
            }
        }
        $this->assertNull($entry->fresh()->removed_at);

        $alert = Alert::factory()->forClient($client)->create(['source_ip' => '192.0.2.77']);
        $this->assertNotNull($this->service()->match($alert));

        $this->service()->remove($entry, 'Server decommissioned', $actor);

        $entry->refresh();
        $this->assertNotNull($entry->removed_at);
        $this->assertSame($actor->id, $entry->removed_by);
        $this->assertNull($this->service()->match($alert), 'A removed entry must stop suppressing');

        $removed = ActivityLog::where('event', AuditEvent::WHITELIST_REMOVED)->sole();
        $this->assertSame($actor->id, $removed->user_id);
        $this->assertSame($client->id, $removed->client_id);
        $this->assertSame('Server decommissioned', $removed->properties['reason']);
        $this->assertSame('192.0.2.77/32', $removed->properties['cidr']);

        // Removing twice (a double-submitted form) changes and logs nothing more.
        $this->service()->remove($entry, 'Second click', $actor);
        $this->assertSame(1, ActivityLog::where('event', AuditEvent::WHITELIST_REMOVED)->count());

        // An all-clients entry is logged without a client, so it is not filed under one client.
        $all = $this->service()->add(['cidr' => '198.51.100.0/24', 'label' => 'Scanner range'], $actor);
        $log = ActivityLog::where('event', AuditEvent::WHITELIST_ADDED)->where('subject_id', $all->id)->sole();
        $this->assertNull($log->client_id);
        $this->assertArrayNotHasKey('client_id', $log->properties);
    }
}
