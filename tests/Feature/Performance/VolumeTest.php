<?php

namespace Tests\Feature\Performance;

use App\Enums\Role;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Incident;
use App\Models\User;
use App\Services\AlertSourceService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * NFR-4: "Dashboard and case list load within 3 seconds with 10,000 alerts; 1,000 alerts processed
 * within 60 seconds." Server time only (no network or browser); measured again on staging in Sprint 7.
 * Run with SOC_PERF_REPORT=1 to print the timings.
 */
class VolumeTest extends TestCase
{
    private function timed(string $what, callable $work): float
    {
        $start = microtime(true);
        $work();
        $seconds = microtime(true) - $start;
        if (getenv('SOC_PERF_REPORT')) {
            fwrite(STDERR, sprintf("%-52s %6.2f s\n", $what, $seconds));
        }

        return $seconds;
    }

    /** 10,000 alerts over 30 days and 500 incidents with cases, inserted in bulk. */
    private function seedVolume(): void
    {
        $clients = Client::factory()->count(5)->create()->modelKeys();
        $analysts = User::factory()->count(5)->withRole(Role::SocAnalyst)->create();
        $analysts->each(fn (User $u) => $u->clients()->sync($clients));
        $severities = ['low', 'medium', 'high', 'critical'];
        $rows = ['incidents' => [], 'cases' => [], 'alerts' => []];
        $first = (int) Incident::max('id') + 1;

        for ($i = 0; $i < 500; $i++) {
            $at = now()->subMinutes($i * 80);
            $common = ['client_id' => $clients[$i % 5], 'severity' => $severities[$i % 4], 'title' => "Incident {$i}", 'created_at' => $at, 'updated_at' => $at];
            $rows['incidents'][] = ['id' => $first + $i, 'rule' => 'R1', 'status' => 'open', 'first_seen_at' => $at, 'last_seen_at' => $at] + $common;
            $done = $i % 3 === 0;
            $rows['cases'][] = ['incident_id' => $first + $i, 'status' => $done ? 'resolved' : ['open', 'in_progress'][$i % 2], 'opened_at' => $at, 'timers_started_at' => $at,
                'ack_due_at' => $at->copy()->addHour(), 'resolve_due_at' => $at->copy()->addDay(), 'assigned_to' => $analysts[$i % 5]->id,
                'acknowledged_at' => $done ? $at->copy()->addMinutes(20) : null, 'resolved_at' => $done ? $at->copy()->addHours(5) : null] + $common;
        }
        for ($i = 0; $i < 10000; $i++) {
            $at = now()->subMinutes(intdiv($i * 43200, 10000));
            $linked = $i % 2 === 0;
            $rows['alerts'][] = ['client_id' => $clients[$linked ? ($i / 2) % 5 : $i % 5], 'channel' => 'api', 'source_tool' => 'Tool-'.($i % 8), 'severity' => $severities[$i % 4],
                'status' => $linked ? 'linked' : 'new', 'incident_id' => $linked ? $first + ($i / 2) % 500 : null, 'title' => 'Volume alert', 'event_type' => ['auth_failure', 'port_scan', 'web_attack'][$i % 3],
                'asset' => 'host-'.($i % 200), 'source_ip' => '203.0.113.'.($i % 254 + 1), 'detected_at' => $at, 'received_at' => $at,
                'raw_payload' => '{}', 'raw_hash' => hash('sha256', '{}'), 'created_at' => $at, 'updated_at' => $at];
        }
        foreach ($rows as $table => $all) {
            foreach (array_chunk($all, 500) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }
        $this->assertSame(10000, Alert::count());
    }

    public function test_dashboard_and_case_list_under_three_seconds_with_10000_alerts(): void
    {
        $this->seedVolume();
        $this->actingAsRole(Role::ItManager);
        $this->get('/dashboard'); // first request compiles the views; the measured ones do not

        $pages = ['/dashboard', '/dashboard?range=7d', '/cases', '/cases?status=all&assigned=all', '/alerts?period=all'];
        foreach ($pages as $url) {
            $this->assertLessThan(3.0, $this->timed("GET {$url}", fn () => $this->get($url)->assertOk()), $url);
        }

        // The fast pages really cover the whole volume.
        $text = fn (string $url) => preg_replace('/\s+/', ' ', strip_tags($this->get($url)->getContent()));
        $this->assertStringContainsString('of 500 results', $text('/cases?status=all&assigned=all'));
        $this->assertStringContainsString('All alerts (10,000)', $text('/alerts?period=all'));
        $this->assertMatchesRegularExpression('/Open cases 333 /', $text('/dashboard')); // 500 less the 167 resolved
    }

    public function test_1000_alerts_processed_within_60_seconds(): void
    {
        $this->seedVolume();
        $admin = User::factory()->withRole(Role::SuperAdmin)->create();
        [, $key] = app(AlertSourceService::class)->register(['name' => 'Perf', 'client_id' => Client::value('id'), 'type' => 'firewall_waf'], $admin);

        // The hard case for correlation: one client, 20 attacker IPs, 40 hosts, all within a few minutes.
        $seconds = $this->timed('1,000 alerts via the API, stored and correlated', function () use ($key) {
            foreach (range(0, 9) as $batch) {
                $alerts = array_map(fn (int $i) => ['external_id' => "p-{$batch}-{$i}", 'severity' => 'low', 'title' => 'Failed login', 'event_type' => 'auth_failure',
                    'asset' => 'srv-'.($i % 40), 'username' => 'user'.($i % 30), 'source_ip' => '198.51.100.'.($i % 20 + 1),
                    'detected_at' => now()->subSeconds(600 - $batch * 60 + $i % 60)->toIso8601String()], range(0, 99));
                $this->withToken($key)->postJson('/api/v1/alerts', ['alerts' => $alerts])->assertCreated()->assertJson(['accepted' => 100]);
            }
        });

        $this->assertLessThan(60.0, $seconds);
        $this->assertSame(0, Alert::where('source_tool', 'Perf')->where('status', 'new')->count(), 'Every alert was correlated');
    }
}
