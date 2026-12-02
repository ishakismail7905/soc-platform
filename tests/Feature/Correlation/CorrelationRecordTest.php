<?php

namespace Tests\Feature\Correlation;

use App\Enums\CaseStatus;
use App\Enums\IncidentStatus;
use App\Enums\Role;
use App\Enums\RuleCode;
use App\Models\Alert;
use App\Models\Client;
use App\Models\CorrelationRule;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\User;
use App\Models\WhitelistEntry;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Sprint 3 data model: correlation rules (FR-3, FR-4), whitelist (FR-4),
 * incidents and cases (FR-5), and the correlation columns on alerts (NFR-3 lock still holds).
 */
class CorrelationRecordTest extends TestCase
{
    public function test_rule_defaults_match_wireframe_08(): void
    {
        $rules = CorrelationRule::orderBy('code')->get()
            ->map(fn (CorrelationRule $r) => [$r->code->value, $r->enabled, $r->threshold, $r->window_minutes, $r->escalate_to?->value])
            ->all();

        $this->assertSame([
            ['R1', true, 2, 15, null],   // same source IP, 2+ alerts, 15 min
            ['R2', true, 5, 5, 'high'],  // brute force, 5 failures, 5 min, escalate to High
            ['R3', true, 2, 30, null],   // same asset, 2+ tools, 30 min
            ['R4', true, 3, 60, null],   // same event type, 3+ hosts, 1 h
        ], $rules);
    }

    public function test_incidents_and_cases_are_client_scoped(): void
    {
        $clientA = Client::factory()->create(['code' => 'CLA']);
        $clientB = Client::factory()->create(['code' => 'CLB']);
        $caseA = IncidentCase::factory()->forIncident(Incident::factory()->forClient($clientA)->create())->create();
        $caseB = IncidentCase::factory()->forIncident(Incident::factory()->forClient($clientB)->create())->create();

        $analyst = User::factory()->withRole(Role::SocAnalyst)->forClients($clientA)->create();
        $this->assertSame([$caseA->incident_id], Incident::visibleTo($analyst)->pluck('id')->all());
        $this->assertSame([$caseA->id], IncidentCase::visibleTo($analyst)->pluck('id')->all());

        $manager = User::factory()->withRole(Role::ItManager)->create();
        $this->assertCount(2, Incident::visibleTo($manager)->get());
        $this->assertCount(2, IncidentCase::visibleTo($manager)->get());

        $nobody = User::factory()->create(['role' => null]);
        $this->assertCount(0, Incident::visibleTo($nobody)->get());
        $this->assertCount(0, IncidentCase::visibleTo($nobody)->get());

        $this->assertSame('INC-'.$caseB->incident_id, $caseB->incident->reference());
        $this->assertSame('CASE-'.$caseB->id, $caseB->reference());
        $this->assertSame(IncidentStatus::Open, $caseB->incident->status);
        $this->assertSame(CaseStatus::Open, $caseB->status);
    }

    public function test_one_case_per_incident(): void
    {
        $incident = Incident::factory()->create();
        IncidentCase::factory()->forIncident($incident)->create();

        $this->expectException(QueryException::class);
        IncidentCase::factory()->forIncident($incident)->create();
    }

    public function test_correlation_columns_can_change_but_received_ones_still_cannot(): void
    {
        $alert = Alert::factory()->create();
        $incident = Incident::factory()->forClient($alert->client)->create();
        $analyst = User::factory()->withRole(Role::SocAnalyst)->create();

        // Triage and correlation write these after the alert is stored.
        DB::table('alerts')->where('id', $alert->id)->update([
            'status' => 'false_positive', 'severity' => 'high', 'incident_id' => $incident->id,
            'correlation_rule' => 'R1', 'triage_reason' => 'Known scanner run by the client',
            'triaged_by' => $analyst->id, 'triaged_at' => now(),
        ]);

        $fresh = $alert->fresh();
        $this->assertSame($incident->id, $fresh->incident->id);
        $this->assertSame(RuleCode::R1, $fresh->correlation_rule);
        $this->assertSame($analyst->id, $fresh->triagedBy->id);

        // The whitelist decision is made once, at ingestion, and is then locked like the raw log.
        $entry = WhitelistEntry::factory()->create();
        foreach (['source_ip' => '198.51.100.9', 'whitelist_entry_id' => $entry->id] as $column => $value) {
            try {
                DB::table('alerts')->where('id', $alert->id)->update([$column => $value]);
                $this->fail("Changing {$column} should have been refused by the database");
            } catch (QueryException $e) {
                $this->assertStringContainsString('alerts raw payload is immutable', $e->getMessage());
            }
        }
    }

    public function test_whitelist_entries_and_incidents_cannot_be_deleted_through_routes(): void
    {
        // Removal is a flag with who and when, never a delete.
        $this->assertTrue(Schema::hasColumns('whitelist_entries', ['removed_at', 'removed_by']));

        foreach (Route::getRoutes() as $route) {
            if (preg_match('#^(rules|whitelist|incidents|cases)(/|$)#', $route->uri())) {
                $this->assertNotContains('DELETE', $route->methods(), $route->uri());
            }
        }
    }

    public function test_security_fields_are_not_mass_assignable(): void
    {
        $incident = new Incident(['client_id' => 1, 'status' => 'merged', 'merged_into_id' => 1, 'title' => 'kept']);
        $this->assertNull($incident->client_id);
        $this->assertNull($incident->merged_into_id);
        $this->assertSame('kept', $incident->title);

        $entry = new WhitelistEntry(['client_id' => 1, 'created_by' => 1, 'removed_at' => now(), 'label' => 'kept']);
        $this->assertNull($entry->client_id);
        $this->assertNull($entry->created_by);
        $this->assertNull($entry->removed_at);

        $rule = new CorrelationRule(['code' => 'R9', 'updated_by' => 1]);
        $this->assertNull($rule->getAttributes()['code'] ?? null);
        $this->assertNull($rule->updated_by);

        // A case has nothing an analyst may set in bulk, so Laravel refuses outright.
        $this->expectException(MassAssignmentException::class);
        new IncidentCase(['client_id' => 1, 'incident_id' => 1]);
    }
}
