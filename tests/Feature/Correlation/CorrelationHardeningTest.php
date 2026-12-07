<?php

namespace Tests\Feature\Correlation;

use App\Enums\AlertSeverity;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Events\ActivityLogged;
use App\Models\Alert;
use App\Models\AlertSource;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Services\CorrelationEngine;
use App\Services\IncidentService;
use App\Services\TriageService;
use App\Support\AuditEvent;
use App\Support\ProcessingTrace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Fixes from the Sprint 3 final review: correlation speed with many related alerts, lock order
 * between correlation and the activity log, the processing trace's auto-case answer, and indexes.
 */
class CorrelationHardeningTest extends TestCase
{
    private Client $client;

    private Carbon $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['code' => 'CLA']);
        $this->t0 = Carbon::parse('2026-12-01 10:00:00');
    }

    private function alert(array $attributes = []): Alert
    {
        static $n = 0;
        $n++;

        return Alert::factory()->create(array_merge([
            'client_id' => $this->client->id,
            'event_type' => 'other',
            'asset' => 'host-'.$n,
            'source_tool' => 'Tool-A',
            'severity' => 'low',
            'source_ip' => null,
            'destination_ip' => null,
            'detected_at' => $this->t0,
            'received_at' => $this->t0,
        ], $attributes));
    }

    private function arrive(array $attributes = []): Alert
    {
        $alert = $this->alert($attributes);
        app(CorrelationEngine::class)->process($alert);

        return $alert->fresh();
    }

    /**
     * PERFORMANCE GUARD (review finding F1). Before the fix, finding the busiest span was O(n²):
     * 600 related alerts took about 5 s per incoming alert while holding the client lock.
     * The bound is deliberately generous; it fails on the quadratic code, not on a slow machine.
     */
    public function test_performance_guard_alert_with_600_related_alerts_correlates_quickly(): void
    {
        Alert::factory()->count(600)
            ->sequence(fn ($s) => ['asset' => 'scan-'.$s->index, 'detected_at' => $this->t0->copy()->addSeconds($s->index)])
            ->create(['client_id' => $this->client->id, 'event_type' => 'other', 'source_tool' => 'Tool-A',
                'severity' => 'low', 'source_ip' => '198.51.100.9', 'destination_ip' => null, 'received_at' => $this->t0]);

        $first = $this->alert(['source_ip' => '198.51.100.9', 'asset' => 'scan-x', 'detected_at' => $this->t0->copy()->addSeconds(600)]);
        $started = microtime(true);
        $outcome = app(CorrelationEngine::class)->process($first);
        $firstTook = microtime(true) - $started;

        $this->assertSame('linked', $outcome->status);
        $this->assertSame(RuleCode::R1, $outcome->rule);

        // The next alert of the same scan continues that incident.
        $next = $this->alert(['source_ip' => '198.51.100.9', 'asset' => 'scan-y', 'detected_at' => $this->t0->copy()->addSeconds(601)]);
        $started = microtime(true);
        $nextOutcome = app(CorrelationEngine::class)->process($next);
        $nextTook = microtime(true) - $started;

        $this->assertSame($outcome->incidentId, $nextOutcome->incidentId);
        $this->assertLessThan(1.5, $firstTook, "first alert took {$firstTook} s");
        $this->assertLessThan(1.5, $nextTook, "next alert took {$nextTook} s");
    }

    /** Records the transaction depth at which each audit row was written. */
    private function watchLogDepth(): \ArrayObject
    {
        $seen = new \ArrayObject;
        Event::listen(ActivityLogged::class, function (ActivityLogged $e) use ($seen) {
            $seen[] = [$e->log->event, DB::transactionLevel()];
        });

        return $seen;
    }

    private function depthOf(\ArrayObject $seen, string $event): ?int
    {
        foreach ($seen as [$name, $depth]) {
            if ($name === $event) {
                return $depth;
            }
        }

        return null;
    }

    /**
     * Review finding F2: writing an audit row while holding the client lock deadlocks against any
     * other audit write for that client (the log row lock and the client row taken in opposite order).
     * Audit rows are now written after the transaction that holds the client lock commits.
     */
    public function test_correlation_and_triage_write_audit_rows_after_releasing_the_client_lock(): void
    {
        $base = DB::transactionLevel();
        $seen = $this->watchLogDepth();

        $this->arrive(['source_ip' => '203.0.113.10']);
        $second = $this->arrive(['source_ip' => '203.0.113.10', 'detected_at' => $this->t0->copy()->addMinute()]);
        $this->assertSame('linked', $second->status);
        $this->assertSame($base, $this->depthOf($seen, AuditEvent::INCIDENT_CREATED));

        $analyst = $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        app(TriageService::class)->markFalsePositive($second, 'Our own vulnerability scanner', $analyst);
        $this->assertSame($base, $this->depthOf($seen, AuditEvent::ALERT_FALSE_POSITIVE));
    }

    public function test_split_move_and_merge_write_audit_rows_after_releasing_the_client_lock(): void
    {
        $analyst = $this->actingAsRole(Role::SocAnalyst, [$this->client]);
        foreach (range(0, 3) as $i) {
            $this->arrive(['source_ip' => '203.0.113.10', 'detected_at' => $this->t0->copy()->addMinutes($i)]);
        }
        $source = Incident::sole();
        $ids = $source->alerts()->orderBy('id')->pluck('id')->all();

        $base = DB::transactionLevel();
        $seen = $this->watchLogDepth();
        $service = app(IncidentService::class);

        $new = $service->split($source, [$ids[0]], 'Separate activity', $analyst);
        $service->move($source, $new, [$ids[1]], 'Belongs with the split', $analyst);
        $service->merge($source, $new, 'One attack after all', $analyst);

        $this->assertSame($base, $this->depthOf($seen, AuditEvent::INCIDENT_SPLIT));
        $this->assertSame($base, $this->depthOf($seen, AuditEvent::ALERTS_MOVED));
        $this->assertSame($base, $this->depthOf($seen, AuditEvent::INCIDENT_MERGED));
    }

    /** Review finding F3: a Critical alert that a rule grouped did not get a case "at once" of its own. */
    public function test_trace_says_what_happened_to_a_critical_alert(): void
    {
        $this->arrive(['source_ip' => '203.0.113.10']);
        $grouped = $this->arrive(['source_ip' => '203.0.113.10', 'severity' => 'critical', 'detected_at' => $this->t0->copy()->addMinute()]);
        $this->assertSame(RuleCode::R1, $grouped->correlation_rule);

        $alone = $this->arrive(['severity' => 'critical', 'event_type' => 'web_attack', 'detected_at' => $this->t0->copy()->addMinutes(2)]);
        $this->assertSame(RuleCode::Auto, $alone->correlation_rule);

        $answer = fn (Alert $a) => collect(ProcessingTrace::for($a))->firstWhere(0, 'Critical alert, or malware on a server?')[1];

        $this->assertSame('Yes → rule R1 matched first; its incident and case cover it', $answer($grouped));
        $this->assertSame('Yes → case opened at once', $answer($alone));
        $this->assertSame('No', $answer($this->arrive(['event_type' => 'port_scan', 'detected_at' => $this->t0->copy()->addMinutes(3)])));
    }

    /** Review finding F4: the platform group lock takes the internal source row by primary key. */
    public function test_platform_group_lock_uses_the_primary_key(): void
    {
        $internal = AlertSource::where('is_internal', true)->sole();

        DB::enableQueryLog();
        app(IncidentService::class)->lockGroup(null);
        $locking = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'for update'))->values();

        $this->assertCount(1, $locking);
        $this->assertStringContainsString('`id` = ?', $locking[0]);
        $this->assertStringNotContainsString('is_internal', $locking[0]);
        $this->assertContains($internal->id, collect(DB::getQueryLog())->last()['bindings']);
    }

    /** Review findings F4 and F5: indexes for the internal source lookup and the platform-abuse counts. */
    public function test_indexes_for_internal_source_and_activity_log_windows(): void
    {
        $columns = fn (string $table) => collect(Schema::getIndexes($table))->pluck('columns')->all();

        $this->assertContains(['event', 'occurred_at'], $columns('activity_logs'));
        $this->assertContains(['is_internal'], $columns('alert_sources'));
    }

    /**
     * Finding F-11 (Sprint 6, timing on staging): every new alert loaded all alerts of its incident, so a
     * burst that becomes one incident got slower with each alert (1,000 alerts took 59 of the allowed 60 s).
     */
    public function test_recalculating_a_large_incident_loads_no_alerts(): void
    {
        $incident = Incident::factory()->create();
        IncidentCase::factory()->forIncident($incident)->create();
        $first = now()->subHours(3)->startOfSecond();
        Alert::factory()->count(60)->create(['client_id' => $incident->client_id, 'incident_id' => $incident->id, 'status' => 'linked',
            'severity' => 'low', 'detected_at' => $first->copy()->addHour()]);
        Alert::factory()->create(['client_id' => $incident->client_id, 'incident_id' => $incident->id, 'status' => 'linked', 'severity' => 'high', 'detected_at' => $first]);
        // Not linked any more, so it must not count.
        Alert::factory()->create(['client_id' => $incident->client_id, 'incident_id' => $incident->id, 'status' => 'false_positive', 'severity' => 'critical', 'detected_at' => now()]);

        $loaded = 0;
        Event::listen('eloquent.retrieved: '.Alert::class, function () use (&$loaded) {
            $loaded++;
        });
        app(IncidentService::class)->recalculate($incident);

        $this->assertSame(0, $loaded);
        $incident->refresh();
        $this->assertSame(AlertSeverity::High, $incident->severity);
        $this->assertTrue($incident->first_seen_at->equalTo($first));
        $this->assertTrue($incident->last_seen_at->equalTo($first->copy()->addHour()));
    }
}
