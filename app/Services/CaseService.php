<?php

namespace App\Services;

use App\Enums\CaseNoteKind;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TargetFlag;
use App\Models\CaseEvidence;
use App\Models\CaseNote;
use App\Models\IncidentCase;
use App\Models\User;
use App\Support\AuditEvent;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The only code that changes a case once it is open (FR-7, FR-8). Every change takes the client
 * lock first (IncidentService::lockGroup, the order correlation and triage use), then locks the
 * case row, and writes one activity-log row with the case as subject after the commit, so the
 * hash-chained log is the case audit trail (FR-10).
 */
class CaseService
{
    /** Assignment is possible while the case is being worked; Resolved waits for review (screen 12). */
    private const ASSIGNABLE = [CaseStatus::Open, CaseStatus::InProgress];

    /**
     * The status machine (FR-8, Figure 3.27): action => [from => to]. Anything not listed is refused.
     * Task 5 adds the IT Manager's close, return and reopen.
     */
    private const TRANSITIONS = [
        'acknowledge' => ['open' => CaseStatus::InProgress],
        'resolve' => ['in_progress' => CaseStatus::Resolved],
    ];

    /** Notes, actions, evidence and the client-data flag: while the case is being worked. */
    private const WORKABLE = [CaseStatus::Open, CaseStatus::InProgress];

    /** D-4: at most this many evidence files per case. */
    public const MAX_EVIDENCE = 20;

    public function __construct(private IncidentService $incidents, private TargetCalculator $targets) {}

    /**
     * Who may be given a case: an active SOC Analyst assigned to the case's client (Table 3.2).
     * Internal platform cases (client null) are hidden from analysts, so only an active IT Manager
     * can take one.
     */
    public static function assignable(?int $clientId): Builder
    {
        $query = User::query()->where('is_active', true);

        return $clientId === null
            ? $query->where('role', Role::ItManager->value)
            : $query->where('role', Role::SocAnalyst->value)
                ->whereHas('clients', fn (Builder $q) => $q->whereKey($clientId));
    }

    /** IT Manager assigns or reassigns a case (FR-8). Status is unchanged: acknowledging is the analyst's step. */
    public function assign(IncidentCase $case, User $assignee, User $actor): IncidentCase
    {
        return DB::transaction(function () use ($case, $assignee, $actor) {
            $this->incidents->lockGroup($case->client_id);
            $case = IncidentCase::whereKey($case->id)->lockForUpdate()->firstOrFail();

            if (! in_array($case->status, self::ASSIGNABLE, true)) {
                throw ValidationException::withMessages(['assignee_id' => "{$case->reference()} is {$case->status->label()}; only Open or In Progress cases can be assigned. Nothing was changed."]);
            }
            if (! self::assignable($case->client_id)->whereKey($assignee->id)->exists()) {
                $who = $case->client_id === null ? 'an active IT Manager (internal platform case)' : 'an active SOC Analyst assigned to this client';
                throw ValidationException::withMessages(['assignee_id' => "Choose {$who}. Nothing was changed."]);
            }
            if ($case->assigned_to === $assignee->id) {
                throw ValidationException::withMessages(['assignee_id' => "{$case->reference()} is already assigned to {$assignee->name}. Nothing was changed."]);
            }

            $previous = $case->assigned_to ? User::find($case->assigned_to) : null;
            $case->forceFill([
                'assigned_to' => $assignee->id,
                'assigned_by' => $actor->id,
                'assigned_at' => now(),
            ])->save();

            $this->incidents->logAfterCommit(AuditEvent::CASE_ASSIGN, $case, [
                'client_id' => $case->client_id,
                'case' => $case->reference(),
                'assigned_to' => ['from' => $previous?->name, 'to' => $assignee->name],
                'assignee_id' => ['from' => $previous?->id, 'to' => $assignee->id],
            ], $actor);

            return $case;
        });
    }

    /** The assignee takes the case: Open → In Progress; the acknowledgement target is met or breached (FR-9). */
    public function acknowledge(IncidentCase $case, User $actor): IncidentCase
    {
        return $this->lockedFor($actor, $case, function (IncidentCase $case) use ($actor) {
            $from = $case->status;
            $this->transition($case, 'acknowledge');

            $now = now();
            $flag = $case->ack_due_at === null ? $case->ack_flag
                : ($now->lessThanOrEqualTo($case->ack_due_at) ? TargetFlag::Met : TargetFlag::Breached);
            $case->forceFill(['acknowledged_at' => $now, 'ack_flag' => $flag])->save();

            $this->log(AuditEvent::CASE_ACKNOWLEDGED, $case, [
                'status' => ['from' => $from->value, 'to' => $case->status->value],
                'ack_flag' => $flag->value,
            ], $actor);

            return $case;
        });
    }

    /** A note or an action taken (FR-7). Internal: never shown to Client Viewers. */
    public function addNote(IncidentCase $case, CaseNoteKind $kind, string $body, User $actor): CaseNote
    {
        return $this->lockedFor($actor, $case, function (IncidentCase $case) use ($kind, $body, $actor) {
            $this->mustBeWorkable($case, 'body');

            $note = new CaseNote(['body' => $body]);
            $note->forceFill(['case_id' => $case->id, 'user_id' => $actor->id, 'kind' => $kind])->save();

            $this->log(AuditEvent::CASE_NOTE_ADDED, $case, [
                'note_id' => $note->id,
                'kind' => $kind->value,
                'length' => mb_strlen($body),
            ], $actor);

            return $note;
        });
    }

    /**
     * An evidence file (D-4). The type was checked by the request (extension and detected content);
     * here the per-case limit is checked under the lock, and the file goes to the private disk under
     * a random name, with its SHA-256 recorded so it can be shown later to be the file uploaded.
     */
    public function addEvidence(IncidentCase $case, UploadedFile $file, User $actor): CaseEvidence
    {
        return $this->lockedFor($actor, $case, function (IncidentCase $case) use ($file, $actor) {
            $this->mustBeWorkable($case, 'file');
            if (CaseEvidence::where('case_id', $case->id)->count() >= self::MAX_EVIDENCE) {
                throw ValidationException::withMessages(['file' => 'A case can hold at most '.self::MAX_EVIDENCE.' evidence files. Nothing was uploaded.']);
            }

            $sha256 = hash_file('sha256', $file->getRealPath());
            $path = Storage::disk('local')->putFile('evidence/'.$case->id, $file);
            if ($path === false) {
                throw ValidationException::withMessages(['file' => 'The file could not be stored. Nothing was uploaded.']);
            }

            try {
                $evidence = new CaseEvidence;
                $evidence->forceFill([
                    'case_id' => $case->id,
                    'user_id' => $actor->id,
                    'original_name' => self::displayName($file->getClientOriginalName()),
                    'stored_path' => $path,
                    'mime' => (string) $file->getMimeType(),
                    'size' => (int) $file->getSize(),
                    'sha256' => $sha256,
                ])->save();
            } catch (Throwable $e) {
                Storage::disk('local')->delete($path);
                throw $e;
            }

            $this->log(AuditEvent::CASE_EVIDENCE_ADDED, $case, [
                'evidence_id' => $evidence->id,
                'file' => $evidence->original_name,
                'size' => $evidence->size,
                'sha256' => $sha256,
            ], $actor);

            return $evidence;
        });
    }

    /** "Client data involved?" Yes/No; Yes flags the case for the IT Manager's notification decision. */
    public function flagClientData(IncidentCase $case, bool $involved, User $actor): IncidentCase
    {
        return $this->lockedFor($actor, $case, function (IncidentCase $case) use ($involved, $actor) {
            $this->mustBeWorkable($case, 'client_data_involved');
            $from = $case->client_data_involved;
            if ($from === $involved) {
                throw ValidationException::withMessages(['client_data_involved' => 'Client data involved is already '.($involved ? 'Yes' : 'No').'. Nothing was changed.']);
            }

            $case->forceFill(['client_data_involved' => $involved])->save();
            $this->log(AuditEvent::CASE_CLIENT_DATA_FLAGGED, $case, [
                'client_data_involved' => ['from' => $from, 'to' => $involved],
            ], $actor);

            return $case;
        });
    }

    /**
     * In Progress → Resolved with root cause, resolution summary and lessons learned (Figure 3.27).
     * The case then waits for IT Manager review (Task 5).
     *
     * @param  array{root_cause: string, resolution_summary: string, lessons_learned: string}  $resolution
     */
    public function resolve(IncidentCase $case, array $resolution, User $actor): IncidentCase
    {
        return $this->lockedFor($actor, $case, function (IncidentCase $case) use ($resolution, $actor) {
            $from = $case->status;
            $this->transition($case, 'resolve');

            $now = now();
            $flag = $case->resolve_due_at === null ? $case->resolve_flag
                : ($now->lessThanOrEqualTo($case->resolve_due_at) ? TargetFlag::Met : TargetFlag::Breached);
            $case->forceFill([
                'resolved_at' => $now,
                'resolved_by' => $actor->id,
                'root_cause' => $resolution['root_cause'],
                'resolution_summary' => $resolution['resolution_summary'],
                'lessons_learned' => $resolution['lessons_learned'],
                'resolve_flag' => $flag,
            ])->save();

            $this->log(AuditEvent::CASE_RESOLVED, $case, [
                'status' => ['from' => $from->value, 'to' => $case->status->value],
                'resolve_flag' => $flag->value,
            ], $actor);

            return $case;
        });
    }

    /**
     * Work the due times out again from the timer start with the case's current severity (FR-9),
     * after a severity change (automatic, or manual in Task 5). An acknowledgement already made
     * keeps its due time and flag; the targets still running start again without a near/breach flag,
     * so the monitor judges them against the new due times. Fills the case; the caller saves it.
     */
    public function refreshTargets(IncidentCase $case): void
    {
        $due = $this->targets->dueTimes($case, $case->timerStart());

        if ($case->acknowledged_at === null) {
            $case->forceFill(['ack_due_at' => $due['ack'], 'ack_unit' => $due['ack_unit'], 'ack_flag' => TargetFlag::None]);
        }
        if ($case->resolved_at === null) {
            $case->forceFill(['resolve_due_at' => $due['resolve'], 'resolve_unit' => $due['resolve_unit'], 'resolve_flag' => TargetFlag::None]);
        }
    }

    /** The name shown and offered on download: no path, no control characters, at most 150 characters. */
    public static function displayName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\p{L}\p{N} ._()\-]/u', '_', $name) ?? 'evidence';
        $name = trim($name, ' .');

        return mb_substr($name === '' ? 'evidence' : $name, -150);
    }

    /** Move the case along the status machine, or refuse with a clear message. */
    private function transition(IncidentCase $case, string $action): void
    {
        $to = self::TRANSITIONS[$action][$case->status->value] ?? null;
        if ($to === null) {
            $allowed = collect(array_keys(self::TRANSITIONS[$action]))->map(fn ($s) => CaseStatus::from($s)->label())->join(' or ');
            throw ValidationException::withMessages(['case' => "{$case->reference()} is {$case->status->label()}; it can be {$this->verb($action)} only when {$allowed}. Nothing was changed."]);
        }

        $case->forceFill(['status' => $to]);
    }

    private function verb(string $action): string
    {
        return ['acknowledge' => 'acknowledged', 'resolve' => 'resolved'][$action] ?? $action;
    }

    private function mustBeWorkable(IncidentCase $case, string $key): void
    {
        if (! in_array($case->status, self::WORKABLE, true)) {
            throw ValidationException::withMessages([$key => "{$case->reference()} is {$case->status->label()}; notes, evidence and the client-data flag can be added only while it is Open or In Progress. Nothing was changed."]);
        }
    }

    /** Client lock first (the order correlation uses), then the case row, inside one transaction. */
    private function locked(IncidentCase $case, Closure $change): mixed
    {
        return DB::transaction(function () use ($case, $change) {
            $this->incidents->lockGroup($case->client_id);

            return $change(IncidentCase::whereKey($case->id)->lockForUpdate()->firstOrFail());
        });
    }

    /**
     * locked() for the analyst's own actions: the policy already checked the assignee, and this
     * checks again under the lock, so a case reassigned a moment ago cannot still be changed.
     */
    private function lockedFor(User $actor, IncidentCase $case, Closure $change): mixed
    {
        return $this->locked($case, function (IncidentCase $case) use ($actor, $change) {
            if ($case->assigned_to !== $actor->id) {
                throw ValidationException::withMessages(['case' => "{$case->reference()} is no longer assigned to you. Nothing was changed."]);
            }

            return $change($case);
        });
    }

    private function log(string $event, IncidentCase $case, array $properties, User $actor): void
    {
        $this->incidents->logAfterCommit($event, $case, [
            'client_id' => $case->client_id,
            'case' => $case->reference(),
        ] + $properties, $actor);
    }
}
