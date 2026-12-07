<?php

namespace App\Services;

use App\Enums\AlertSeverity;
use App\Enums\CaseNoteKind;
use App\Enums\CaseStatus;
use App\Enums\IncidentStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Enums\TargetFlag;
use App\Http\Requests\Cases\AttachEvidenceRequest;
use App\Models\CaseComment;
use App\Models\CaseEvidence;
use App\Models\CaseNote;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Models\User;
use App\Support\AuditEvent;
use App\Support\Settings;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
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
     * The status machine (FR-8, Figure 3.27, wireframe 12): from => [to => action]. Anything not
     * listed is refused by transition(), including every move out of Merged or Dismissed.
     */
    private const TRANSITIONS = [
        'open' => ['in_progress' => 'acknowledge'],
        'in_progress' => ['resolved' => 'resolve'],
        'resolved' => ['closed' => 'close', 'in_progress' => 'return'],
        'closed' => ['open' => 'reopen'],
    ];

    /** Who may take each step: the assignee (analyst's work) or a holder of cases.close (IT Manager review). */
    private const ACTORS = [
        'acknowledge' => 'assignee',
        'resolve' => 'assignee',
        'close' => 'reviewer',
        'return' => 'reviewer',
        'reopen' => 'reviewer',
    ];

    private const VERBS = [
        'acknowledge' => 'acknowledged',
        'resolve' => 'resolved',
        'close' => 'closed',
        'return' => 'returned to the analyst',
        'reopen' => 'reopened',
    ];

    /** The IT Manager may change severity until the case is closed (wireframe 12 shows it on a Resolved case). */
    private const SEVERITY_CHANGEABLE = [CaseStatus::Open, CaseStatus::InProgress, CaseStatus::Resolved];

    /** Notes, actions, evidence and the client-data flag: while the case is being worked. */
    private const WORKABLE = [CaseStatus::Open, CaseStatus::InProgress];

    /** Triage (merge, split, move, false positive) may touch a case only while it is being worked. */
    private const TRIAGE_CHANGEABLE = [CaseStatus::Open, CaseStatus::InProgress];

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
        return $this->transition($case, CaseStatus::InProgress, $actor, ['action' => 'acknowledge']);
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
                    'mime' => AttachEvidenceRequest::detectedType($file),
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
     * The case then waits for IT Manager review.
     *
     * @param  array{root_cause: string, resolution_summary: string, lessons_learned: string}  $resolution
     */
    public function resolve(IncidentCase $case, array $resolution, User $actor): IncidentCase
    {
        return $this->transition($case, CaseStatus::Resolved, $actor, ['action' => 'resolve'] + $resolution);
    }

    /** IT Manager accepts the resolution: Resolved → Closed; the incident closes with it. */
    public function close(IncidentCase $case, User $actor): IncidentCase
    {
        return $this->transition($case, CaseStatus::Closed, $actor, ['action' => 'close']);
    }

    /** IT Manager sends the case back: Resolved → In Progress, with a comment kept as a case note. */
    public function returnToAnalyst(IncidentCase $case, string $comment, User $actor): IncidentCase
    {
        return $this->transition($case, CaseStatus::InProgress, $actor, ['action' => 'return', 'comment' => $comment]);
    }

    /** The issue recurred (D-5): Closed → Open, back to assignment with fresh response targets. */
    public function reopen(IncidentCase $case, User $actor): IncidentCase
    {
        return $this->transition($case, CaseStatus::Open, $actor, ['action' => 'reopen']);
    }

    /**
     * The one status machine (FR-8, Review Focus 3). Takes the client lock and the case row, checks
     * the move against TRANSITIONS and the actor against ACTORS, makes the change and logs one
     * CASE_* row with from/to after the commit. A refused move throws a ValidationException with a
     * plain message before anything is written, so nothing is logged as done.
     *
     * $context: 'action' pins the step a button meant (so a stale "Acknowledge" cannot become a
     * return); 'root_cause', 'resolution_summary', 'lessons_learned' for resolve; 'comment' for return.
     */
    public function transition(IncidentCase $case, CaseStatus $to, User $actor, array $context = []): IncidentCase
    {
        return $this->locked($case, function (IncidentCase $case) use ($to, $actor, $context) {
            $from = $case->status;
            $action = self::TRANSITIONS[$from->value][$to->value] ?? null;
            $wanted = $context['action'] ?? null;
            if ($action === null || ($wanted !== null && $wanted !== $action)) {
                throw ValidationException::withMessages(['case' => $this->refusal($case, $to, $wanted)]);
            }
            $this->mayTake($case, $action, $actor);

            $properties = match ($action) {
                'acknowledge' => $this->applyAcknowledge($case),
                'resolve' => $this->applyResolve($case, $context, $actor),
                'close' => $this->applyClose($case, $actor),
                'return' => $this->applyReturn($case, $context, $actor),
                'reopen' => $this->applyReopen($case),
            };
            $case->forceFill(['status' => $to])->save();

            $event = [
                'acknowledge' => AuditEvent::CASE_ACKNOWLEDGED,
                'resolve' => AuditEvent::CASE_RESOLVED,
                'close' => AuditEvent::CASE_CLOSED,
                'return' => AuditEvent::CASE_RETURNED,
                'reopen' => AuditEvent::CASE_REOPENED,
            ][$action];
            $this->log($event, $case, ['status' => ['from' => $from->value, 'to' => $to->value]] + $properties, $actor);

            return $case;
        });
    }

    /**
     * D-6: the IT Manager sets the severity with a reason. From then on correlation leaves this case's
     * severity alone (severity_manual), and the running targets are worked out again from the timer start.
     */
    public function changeSeverity(IncidentCase $case, AlertSeverity $severity, string $reason, User $actor): IncidentCase
    {
        return $this->locked($case, function (IncidentCase $case) use ($severity, $reason, $actor) {
            $this->mustHold($case, $actor, Permission::CasesChangeSeverity, 'severity', 'change the severity of');
            if (! in_array($case->status, self::SEVERITY_CHANGEABLE, true)) {
                throw ValidationException::withMessages(['severity' => "{$case->reference()} is {$case->status->label()}; severity can be changed only while it is Open, In Progress or Resolved. Nothing was changed."]);
            }
            if ($case->severity === $severity) {
                throw ValidationException::withMessages(['severity' => "{$case->reference()} is already {$severity->label()}. Nothing was changed."]);
            }

            $from = $case->severity;
            $case->forceFill(['severity' => $severity, 'severity_manual' => true]);
            $this->refreshTargets($case);
            $case->save();

            $this->log(AuditEvent::CASE_SEVERITY_CHANGED, $case, [
                'severity' => ['from' => $from->value, 'to' => $severity->value],
                'reason' => $reason,
                'ack_due_at' => $this->stamp($case->ack_due_at),
                'resolve_due_at' => $this->stamp($case->resolve_due_at),
            ], $actor);

            return $case;
        });
    }

    /**
     * The client-notification record (FR-7, Figure 3.27): only once the analyst has flagged client
     * data as involved. The IT Manager enters when the client was told; it cannot be in the future
     * or before the case opened. Correcting the time is allowed and logged with from/to.
     */
    public function recordClientNotified(IncidentCase $case, Carbon $notifiedAt, User $actor): IncidentCase
    {
        return $this->locked($case, function (IncidentCase $case) use ($notifiedAt, $actor) {
            $this->mustHold($case, $actor, Permission::CasesClose, 'notified_at', 'record the client notification for');
            $notifiedAt = $notifiedAt->copy()->setTimezone(config('app.timezone'))->startOfMinute();

            $error = match (true) {
                in_array($case->status, [CaseStatus::Merged, CaseStatus::Dismissed], true) => "{$case->reference()} is {$case->status->label()}; there is no notification to record.",
                $case->client_data_involved !== true => "Client data involved is not Yes on {$case->reference()}, so there is no client notification to record. The analyst sets that flag.",
                $notifiedAt->greaterThan(now()) => 'The notification time cannot be in the future.',
                $notifiedAt->lessThan($case->opened_at->copy()->startOfMinute()) => 'The notification time cannot be before the case opened ('.$this->stamp($case->opened_at).').',
                $case->client_notified_at?->equalTo($notifiedAt) ?? false => 'That notification time is already recorded.',
                default => null,
            };
            if ($error !== null) {
                throw ValidationException::withMessages(['notified_at' => $error.' Nothing was changed.']);
            }

            $from = $case->client_notified_at;
            $case->forceFill(['client_notified_at' => $notifiedAt, 'client_notified_by' => $actor->id])->save();

            $this->log(AuditEvent::CASE_CLIENT_NOTIFIED, $case, [
                'client_notified_at' => ['from' => $this->stamp($from), 'to' => $this->stamp($notifiedAt)],
            ], $actor);

            return $case;
        });
    }

    /**
     * The wording the client reads in the portal (D-1); null goes back to the neutral default.
     * The policy is checked again under the lock, so a case reassigned a moment ago is refused.
     */
    public function changeClientSummary(IncidentCase $case, ?string $summary, User $actor): IncidentCase
    {
        return $this->locked($case, function (IncidentCase $case) use ($summary, $actor) {
            if (! $actor->can('editClientSummary', $case)) {
                throw new AuthorizationException;
            }
            if (! ClientPortal::shows($case)) {
                throw ValidationException::withMessages(['client_summary' => "{$case->reference()} is not shown in the client portal, so it has no client summary. Nothing was changed."]);
            }
            $from = $case->client_summary;
            if ($from === $summary) {
                throw ValidationException::withMessages(['client_summary' => 'The client summary already says that. Nothing was changed.']);
            }

            $case->forceFill(['client_summary' => $summary])->save();
            $this->log(AuditEvent::CASE_CLIENT_SUMMARY_CHANGED, $case, ['client_summary' => ['from' => $from, 'to' => $summary]], $actor);

            return $case;
        });
    }

    /**
     * A Client Viewer's comment on a case they can see (D-3). The switch and the scope are checked
     * again under the lock: a case merged a moment ago is refused like any other hidden case.
     */
    public function addClientComment(IncidentCase $case, string $body, User $actor): CaseComment
    {
        return $this->locked($case, function (IncidentCase $case) use ($body, $actor) {
            $allowed = $actor->can(Permission::PortalComment->value)
                && Settings::fresh(Settings::PORTAL_COMMENTS)
                && app(ClientPortal::class)->casesFor($actor)->whereKey($case->id)->exists();
            if (! $allowed) {
                throw new AuthorizationException;
            }

            $comment = new CaseComment(['body' => $body]);
            $comment->forceFill(['case_id' => $case->id, 'user_id' => $actor->id])->save();
            $this->log(AuditEvent::CASE_CLIENT_COMMENT, $case, ['comment_id' => $comment->id, 'length' => mb_strlen($body)], $actor);

            return $comment;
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

    /**
     * Review finding I-1: triage must not get round the status machine or the assignee. Called by
     * IncidentService and TriageService with the client lock and this case row already held.
     * A Resolved or Closed case is handled through case review, so triage cannot change it at all.
     * An assigned case belongs to its analyst: only they, or a holder of cases.assign (IT Manager,
     * Super Admin), may merge it away, dismiss it, or split or move its alerts. An unassigned Open
     * case is open to anyone with alerts.triage. $checkAssignee is false for a merge or move target,
     * which only gains alerts.
     */
    public function guardTriage(?IncidentCase $case, User $actor, string $key, bool $checkAssignee = true): void
    {
        if ($case === null || in_array($case->status, [CaseStatus::Merged, CaseStatus::Dismissed], true)) {
            return;
        }
        if (! in_array($case->status, self::TRIAGE_CHANGEABLE, true)) {
            throw ValidationException::withMessages([$key => "{$case->reference()} is {$case->status->label()}; it is handled through case review, not triage. Nothing was changed."]);
        }
        if (! $checkAssignee || $case->assigned_to === null || $case->assigned_to === $actor->id) {
            return;
        }
        $manager = ($actor->role?->allows(Permission::CasesAssign) ?? false)
            && IncidentCase::visibleTo($actor)->whereKey($case->id)->exists();
        if (! $manager) {
            $name = User::find($case->assigned_to)?->name ?? 'another analyst';
            throw ValidationException::withMessages([$key => "{$case->reference()} is assigned to {$name}; only they or an IT Manager can change its alerts. Nothing was changed."]);
        }
    }

    /**
     * A case ended by triage (I-1): merged into another case, or dismissed because its last alert
     * became a false positive. Takes the same locks as every other case change (already held by the
     * triage caller), checks guardTriage again and writes CASE_MERGED or CASE_DISMISSED with from/to.
     */
    public function endByTriage(IncidentCase $case, CaseStatus $to, User $actor, array $context = []): IncidentCase
    {
        if (! in_array($to, [CaseStatus::Merged, CaseStatus::Dismissed], true)) {
            throw new InvalidArgumentException('Triage can only end a case as merged or dismissed.');
        }

        return $this->locked($case, function (IncidentCase $case) use ($to, $actor, $context) {
            $from = $case->status;
            if (! in_array($from, self::TRIAGE_CHANGEABLE, true)) {
                throw ValidationException::withMessages(['case' => "{$case->reference()} is {$from->label()}; it is handled through case review, not triage. Nothing was changed."]);
            }
            $this->guardTriage($case, $actor, 'case');

            $case->forceFill(['status' => $to])->save();
            $event = $to === CaseStatus::Merged ? AuditEvent::CASE_MERGED : AuditEvent::CASE_DISMISSED;
            $this->log($event, $case, ['status' => ['from' => $from->value, 'to' => $to->value]] + $context, $actor);

            return $case;
        });
    }

    /** The name shown and offered on download: no path, no control characters, at most 150 characters. */
    public static function displayName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\p{L}\p{N} ._()\-]/u', '_', $name) ?? 'evidence';
        $name = trim($name, ' .');

        return mb_substr($name === '' ? 'evidence' : $name, -150);
    }

    private function applyAcknowledge(IncidentCase $case): array
    {
        $now = now();
        $flag = $case->ack_due_at === null ? $case->ack_flag
            : ($now->lessThanOrEqualTo($case->ack_due_at) ? TargetFlag::Met : TargetFlag::Breached);
        $case->forceFill(['acknowledged_at' => $now, 'ack_flag' => $flag]);

        return ['ack_flag' => $flag->value];
    }

    private function applyResolve(IncidentCase $case, array $context, User $actor): array
    {
        $fields = ['root_cause', 'resolution_summary', 'lessons_learned'];
        foreach ($fields as $field) {
            if (! is_string($context[$field] ?? null) || trim($context[$field]) === '') {
                throw ValidationException::withMessages([$field => 'Root cause, resolution summary and lessons learned are all required. Nothing was changed.']);
            }
        }

        // A returned or reopened case is resolved again: the earlier wording stays in the hash-chained log.
        $previous = $case->root_cause === null ? null : [
            'root_cause' => $case->root_cause,
            'resolution_summary' => $case->resolution_summary,
            'lessons_learned' => $case->lessons_learned,
        ];

        $now = now();
        $flag = $case->resolve_due_at === null ? $case->resolve_flag
            : ($now->lessThanOrEqualTo($case->resolve_due_at) ? TargetFlag::Met : TargetFlag::Breached);
        $case->forceFill([
            'resolved_at' => $now,
            'resolved_by' => $actor->id,
            'root_cause' => $context['root_cause'],
            'resolution_summary' => $context['resolution_summary'],
            'lessons_learned' => $context['lessons_learned'],
            'resolve_flag' => $flag,
        ]);

        return ['resolve_flag' => $flag->value] + ($previous ? ['previous_resolution' => $previous] : []);
    }

    private function applyClose(IncidentCase $case, User $actor): array
    {
        $case->forceFill(['closed_at' => now(), 'closed_by' => $actor->id]);
        $incident = $this->setIncidentStatus($case, IncidentStatus::Open, IncidentStatus::Closed);

        return ['incident' => $incident];
    }

    /** Back to the analyst's investigation step: the resolution target runs again until they resolve. */
    private function applyReturn(IncidentCase $case, array $context, User $actor): array
    {
        $comment = is_string($context['comment'] ?? null) ? trim($context['comment']) : '';
        if ($comment === '' || mb_strlen($comment) > 5000) {
            throw ValidationException::withMessages(['comment' => 'Write a comment for the analyst (up to 5000 characters) when returning a case. Nothing was changed.']);
        }

        $note = new CaseNote(['body' => $comment]);
        $note->forceFill(['case_id' => $case->id, 'user_id' => $actor->id, 'kind' => CaseNoteKind::ReturnComment])->save();
        // The resolution due time is worked out again (same timer start, current severity) and runs without a flag.
        $case->forceFill(['resolved_at' => null, 'resolved_by' => null]);
        $this->refreshTargets($case);

        return ['note_id' => $note->id];
    }

    /**
     * D-5: back to assignment with fresh targets from now. Who had it, when it was acknowledged,
     * resolved and closed stay in the log; the case fields are cleared so the new round starts clean.
     * The root cause text is kept until the next resolve, which logs it as previous_resolution.
     */
    private function applyReopen(IncidentCase $case): array
    {
        $previous = $case->assigned_to ? User::find($case->assigned_to) : null;
        $case->forceFill([
            'assigned_to' => null,
            'assigned_by' => null,
            'assigned_at' => null,
            'acknowledged_at' => null,
            'resolved_at' => null,
            'resolved_by' => null,
            'closed_at' => null,
            'closed_by' => null,
            'timers_started_at' => now(),
            'reopened_count' => $case->reopened_count + 1,
        ]);
        $this->refreshTargets($case);
        $incident = $this->setIncidentStatus($case, IncidentStatus::Closed, IncidentStatus::Open);

        return [
            'assigned_to' => ['from' => $previous?->name, 'to' => null],
            'reopened_count' => $case->reopened_count,
            'ack_due_at' => $this->stamp($case->ack_due_at),
            'resolve_due_at' => $this->stamp($case->resolve_due_at),
            'incident' => $incident,
        ];
    }

    /** The incident follows its case on close and reopen; locked after the client lock and the case row. */
    private function setIncidentStatus(IncidentCase $case, IncidentStatus $from, IncidentStatus $to): ?string
    {
        $incident = Incident::whereKey($case->incident_id)->lockForUpdate()->first();
        if ($incident !== null && $incident->status === $from) {
            $incident->forceFill(['status' => $to])->save();
        }

        return $incident?->reference();
    }

    /** The assignee for the analyst's steps; cases.close (and the case in scope) for the review steps. */
    private function mayTake(IncidentCase $case, string $action, User $actor): void
    {
        if (self::ACTORS[$action] === 'assignee') {
            if ($case->assigned_to === null || $case->assigned_to !== $actor->id) {
                throw ValidationException::withMessages(['case' => "{$case->reference()} is not assigned to you; only its assigned analyst can have it {$this->verb($action)}. Nothing was changed."]);
            }

            return;
        }

        $this->mustHold($case, $actor, Permission::CasesClose, 'case', 'close, return or reopen');

        // Review finding I-2, four eyes: whoever resolved the case cannot also accept or return it.
        if (in_array($action, ['close', 'return'], true) && $case->resolved_by !== null && $case->resolved_by === $actor->id) {
            throw ValidationException::withMessages(['case' => 'The person who resolved a case cannot also approve it. Ask another IT Manager or the Super Admin.']);
        }
    }

    private function mustHold(IncidentCase $case, User $actor, Permission $permission, string $key, string $what): void
    {
        $allowed = ($actor->role?->allows($permission) ?? false)
            && IncidentCase::visibleTo($actor)->whereKey($case->id)->exists();
        if (! $allowed) {
            throw ValidationException::withMessages([$key => "Only the IT Manager can {$what} {$case->reference()}. Nothing was changed."]);
        }
    }

    /** A plain refusal: what the case is, and what can happen to it from here. */
    private function refusal(IncidentCase $case, CaseStatus $to, ?string $wanted): string
    {
        $ref = $case->reference();
        $status = $case->status->label();

        if ($wanted !== null && isset(self::VERBS[$wanted])) {
            $allowed = collect(self::TRANSITIONS)
                ->filter(fn (array $moves) => in_array($wanted, $moves, true))
                ->keys()->map(fn (string $s) => CaseStatus::from($s)->label())->join(' or ');

            return "{$ref} is {$status}; it can be {$this->verb($wanted)} only when {$allowed}. Nothing was changed.";
        }

        $options = collect(self::TRANSITIONS[$case->status->value] ?? [])->map(fn (string $action) => $this->verb($action))->values();

        return $options->isEmpty()
            ? "{$ref} is {$status}; a {$status} case does not change status. Nothing was changed."
            : "{$ref} is {$status} and cannot move to {$to->label()}. From {$status} it can only be {$options->join(' or ')}. Nothing was changed.";
    }

    private function verb(string $action): string
    {
        return self::VERBS[$action] ?? $action;
    }

    private function stamp(?Carbon $time): ?string
    {
        return $time === null ? null : $time->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i').' MYT';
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
