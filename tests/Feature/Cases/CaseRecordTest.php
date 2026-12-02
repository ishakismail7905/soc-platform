<?php

namespace Tests\Feature\Cases;

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TargetFlag;
use App\Models\CaseEvidence;
use App\Models\CaseNote;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\ResponseTarget;
use App\Models\User;
use App\Policies\IncidentCasePolicy;
use App\Support\AuditEvent;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Sprint 4 data model: the case record (FR-7), its append-only notes and evidence (FR-10),
 * the response-target table (FR-9) and who may do what to a case (Table 3.2).
 */
class CaseRecordTest extends TestCase
{
    public function test_fr9_default_targets_seeded(): void
    {
        $targets = ResponseTarget::whereNull('client_id')->get()
            ->sortBy(fn (ResponseTarget $t) => array_search($t->severity->value, ['critical', 'high', 'medium', 'low'], true))
            ->map(fn (ResponseTarget $t) => [$t->severity->value, $t->ack_value, $t->ack_unit->value, $t->resolve_value, $t->resolve_unit->value])
            ->values()->all();

        // FR-9: Critical 15 min / 4 h, High 1 h / 24 h, Medium 4 h / 3 working days, Low 1 working day / 7 working days.
        $this->assertSame([
            ['critical', 15, 'minutes', 4, 'hours'],
            ['high', 1, 'hours', 24, 'hours'],
            ['medium', 4, 'hours', 3, 'working_days'],
            ['low', 1, 'working_days', 7, 'working_days'],
        ], $targets);

        $this->assertSame(75, config('soc.targets.near_percent'));

        // One default per severity: a second "all clients" Critical row is refused even though client_id is null.
        $this->expectException(QueryException::class);
        DB::table('response_targets')->insert([
            'client_id' => null, 'severity' => 'critical', 'ack_value' => 30, 'ack_unit' => 'minutes',
            'resolve_value' => 8, 'resolve_unit' => 'hours', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_case_record_has_the_fr7_fields(): void
    {
        $this->assertTrue(Schema::hasColumns('cases', [
            'title', 'assigned_to', 'assigned_by', 'assigned_at', 'acknowledged_at', 'resolved_at', 'resolved_by',
            'closed_at', 'closed_by', 'root_cause', 'resolution_summary', 'lessons_learned', 'client_data_involved',
            'client_notified_at', 'client_notified_by', 'severity_manual', 'ack_due_at', 'resolve_due_at',
            'ack_flag', 'resolve_flag', 'reopened_count',
        ]));

        $case = IncidentCase::factory()->create()->fresh();
        $this->assertSame($case->incident->title, $case->title);
        $this->assertSame(TargetFlag::None, $case->ack_flag);
        $this->assertSame(TargetFlag::None, $case->resolve_flag);
        $this->assertFalse($case->severity_manual);
        $this->assertNull($case->client_data_involved);
        $this->assertSame(0, $case->reopened_count);

        $this->assertSame(['open', 'in_progress', 'resolved', 'closed', 'merged', 'dismissed'], array_column(CaseStatus::cases(), 'value'));
        $this->assertSame('In Progress', CaseStatus::InProgress->label());

        foreach (['CASE_ASSIGN', 'CASE_ACKNOWLEDGED', 'CASE_NOTE_ADDED', 'CASE_EVIDENCE_ADDED', 'CASE_CLIENT_DATA_FLAGGED',
            'CASE_RESOLVED', 'CASE_RETURNED', 'CASE_CLOSED', 'CASE_REOPENED', 'CASE_SEVERITY_CHANGED',
            'CASE_CLIENT_NOTIFIED', 'TARGET_NEAR', 'TARGET_BREACH', 'TARGETS_UPDATED'] as $code) {
            $this->assertContains($code, AuditEvent::all());
        }
    }

    public function test_notes_and_evidence_are_append_only(): void
    {
        $case = IncidentCase::factory()->create();
        $analyst = User::factory()->withRole(Role::SocAnalyst)->create();

        $note = new CaseNote;
        $note->forceFill(['case_id' => $case->id, 'user_id' => $analyst->id, 'kind' => 'note', 'body' => 'Blocked 203.0.113.50 at the firewall.'])->save();
        $evidence = new CaseEvidence;
        $evidence->forceFill([
            'case_id' => $case->id, 'user_id' => $analyst->id, 'original_name' => 'firewall.log',
            'stored_path' => 'evidence/'.str_repeat('a', 40), 'mime' => 'text/plain', 'size' => 120, 'sha256' => str_repeat('b', 64),
        ])->save();

        $this->assertNotNull($note->fresh()->created_at);
        $this->assertSame([$note->id], $case->notes()->pluck('id')->all());
        $this->assertSame([$evidence->id], $case->evidence()->pluck('id')->all());

        // Layer 1: the application refuses.
        foreach ([fn () => $note->update(['body' => 'edited']), fn () => $note->delete(),
            fn () => $evidence->forceFill(['original_name' => 'x.log'])->save(), fn () => $evidence->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('The model allowed a change');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        // Layer 2: the database refuses, even for raw SQL.
        foreach (['case_notes' => ['body' => 'edited'], 'case_evidence' => ['sha256' => str_repeat('c', 64)]] as $table => $change) {
            foreach ([fn () => DB::table($table)->update($change), fn () => DB::table($table)->delete()] as $attempt) {
                try {
                    $attempt();
                    $this->fail("{$table} allowed a raw change");
                } catch (QueryException $e) {
                    $this->assertStringContainsString("{$table} is append-only", $e->getMessage());
                }
            }
        }

        $this->assertSame('Blocked 203.0.113.50 at the firewall.', $note->fresh()->body);
        $this->assertSame(str_repeat('b', 64), $evidence->fresh()->sha256);
    }

    public function test_policy_matrix_follows_table_3_2(): void
    {
        $this->assertInstanceOf(IncidentCasePolicy::class, Gate::getPolicyFor(IncidentCase::class));

        $clientA = Client::factory()->create(['code' => 'CLA']);
        $clientB = Client::factory()->create(['code' => 'CLB']);

        $users = [
            'admin' => User::factory()->withRole(Role::SuperAdmin)->create(),
            'manager' => User::factory()->withRole(Role::ItManager)->create(),
            'assignee' => User::factory()->withRole(Role::SocAnalyst)->forClients($clientA)->create(),
            'colleague' => User::factory()->withRole(Role::SocAnalyst)->forClients($clientA)->create(),
            'other_client' => User::factory()->withRole(Role::SocAnalyst)->forClients($clientB)->create(),
            'viewer' => User::factory()->withRole(Role::ClientViewer)->forClients($clientA)->create(),
            'auditor' => User::factory()->withRole(Role::Auditor)->create(),
            'no_role' => User::factory()->create(['role' => null]),
        ];

        $case = IncidentCase::factory()->forIncident(Incident::factory()->forClient($clientA)->create())->create();
        $case->forceFill(['assigned_to' => $users['assignee']->id])->save();

        $abilities = ['view', 'work', 'assign', 'changeSeverity', 'close', 'printOwn'];
        $expected = [
            'admin' => ['view', 'assign', 'changeSeverity', 'close'],
            'manager' => ['view', 'assign', 'changeSeverity', 'close'],
            'assignee' => ['view', 'work', 'printOwn'],
            'colleague' => ['view'],          // same client, not the assignee (D-1)
            'other_client' => [],
            'viewer' => [],                   // the sanitised portal is Sprint 5
            'auditor' => [],                  // closed cases only
            'no_role' => [],
        ];
        foreach ($expected as $name => $allowed) {
            foreach ($abilities as $ability) {
                $this->assertSame(in_array($ability, $allowed, true), $users[$name]->can($ability, $case), "{$name} {$ability}");
            }
        }

        // The Auditor reads closed cases, and only reads them.
        $case->forceFill(['status' => CaseStatus::Closed])->save();
        $this->assertTrue($users['auditor']->can('view', $case));
        foreach (array_diff($abilities, ['view']) as $ability) {
            $this->assertFalse($users['auditor']->can($ability, $case), "auditor {$ability}");
        }

        // An assignee who loses the client loses the case too.
        $moved = IncidentCase::factory()->forIncident(Incident::factory()->forClient($clientB)->create())->create();
        $moved->forceFill(['assigned_to' => $users['assignee']->id])->save();
        foreach (['view', 'work', 'printOwn'] as $ability) {
            $this->assertFalse($users['assignee']->can($ability, $moved), "unassigned client {$ability}");
        }

        // Internal platform cases (no client) are visible to all-client roles only, through the same scope.
        $internal = IncidentCase::factory()->forIncident(Incident::factory()->create(['client_id' => null]))->create();
        $internal->forceFill(['assigned_to' => $users['assignee']->id])->save();
        $this->assertTrue($users['manager']->can('view', $internal));
        $this->assertFalse($users['assignee']->can('view', $internal));
        $this->assertFalse($users['assignee']->can('work', $internal));
    }

    public function test_case_fields_not_mass_assignable(): void
    {
        $note = new CaseNote(['case_id' => 1, 'user_id' => 1, 'kind' => 'return_comment', 'body' => 'kept']);
        $this->assertNull($note->case_id);
        $this->assertNull($note->user_id);
        $this->assertNull($note->kind);
        $this->assertSame('kept', $note->body);

        $target = new ResponseTarget(['client_id' => 1, 'severity' => 'critical', 'updated_by' => 1, 'ack_value' => 30, 'reason' => 'Contract']);
        $this->assertNull($target->client_id);
        $this->assertNull($target->updated_by);
        $this->assertNull($target->getAttributes()['severity'] ?? null);
        $this->assertSame(30, $target->ack_value);

        // Evidence and the case itself have nothing a form may set in bulk, so Laravel refuses outright.
        try {
            new CaseEvidence(['stored_path' => '../../.env']);
            $this->fail('Evidence accepted mass assignment');
        } catch (MassAssignmentException) {
        }

        $this->expectException(MassAssignmentException::class);
        new IncidentCase(['assigned_to' => 1, 'status' => 'closed', 'severity_manual' => true]);
    }
}
