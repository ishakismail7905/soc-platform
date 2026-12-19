@extends('layouts.app')

@section('section', 'Monitoring / '.($isAnalyst ? 'My Cases' : 'Incident Cases'))
@section('title', $case->reference())

@section('content')
@php
    $tz = config('app.timezone');
    $local = fn ($t) => $t?->copy()->setTimezone($tz);
    $short = fn ($t) => $t === null ? '—' : ($local($t)->isSameDay(now()->setTimezone($tz)) ? $local($t)->format('H:i') : $local($t)->format('d M H:i'));
    $working = in_array($case->status, [\App\Enums\CaseStatus::Open, \App\Enums\CaseStatus::InProgress], true);
    $assets = $alerts->pluck('asset')->filter()->unique()->values();
    $review = $canClose || $canChangeSeverity || $canAssign;
    $finished = in_array($case->status, [\App\Enums\CaseStatus::Merged, \App\Enums\CaseStatus::Dismissed], true);
    $reviewing = $canClose && $case->status === \App\Enums\CaseStatus::Resolved;
    $tabs = ['timeline' => 'Timeline', 'alerts' => 'Linked alerts ('.$alerts->count().')', 'evidence' => 'Evidence ('.$evidence->count().')', 'audit' => 'Audit trail'];
@endphp

@if ($errors->any())
    <div class="alert alert-danger py-2 small" role="alert">{{ $errors->first() }}</div>
@endif
@if ($newAlerts > 0)
    <div class="alert alert-warning small" role="alert">
        {{ $newAlerts }} new {{ Str::plural('alert', $newAlerts) }} joined this case since it was last worked on.
        <a href="{{ route('cases.show', [$case->id, 'tab' => 'alerts']) }}" class="alert-link">Check the linked alerts</a>, then add a note to clear this message.
    </div>
@endif

<div class="card mb-3">
    <div class="card-body">
        <div class="d-flex align-items-start gap-2 mb-1">
            <h2 class="h5 fw-bold mb-0 me-auto">{{ $case->reference() }} · {{ $case->title }}</h2>
            <span class="badge {{ $case->severity->badgeClass() }}">{{ $case->severity->label() }}</span>
            <span class="status">{{ $case->status->label() }}</span>
        </div>
        <p class="small text-body-secondary mb-3">
            {{ $case->client?->name ?? 'Internal (SOC Platform)' }}
            @if ($assets->isNotEmpty()) · {{ $assets->join(', ') }} @endif
            · Opened {{ $local($case->opened_at)->format('d M H:i') }} MYT by rule {{ $case->incident?->rule?->value ?? '—' }}
            @if ($case->incident)
                · <a href="{{ route('incidents.show', $case->incident_id) }}">{{ $case->incident->reference() }}</a>
            @endif
        </p>

        <div class="d-flex flex-wrap gap-2 mb-2">
            @if ($canWork && $case->status === \App\Enums\CaseStatus::Open)
                <form method="POST" action="{{ route('cases.acknowledge', $case->id) }}">
                    @csrf
                    <button type="submit" class="btn btn-dark btn-sm">Acknowledge</button>
                </form>
            @endif
            @if ($canWork && $working)
                <a href="{{ route('cases.show', $case->id) }}#note" class="btn btn-outline-dark btn-sm">Add note / action</a>
                <a href="{{ route('cases.show', [$case->id, 'tab' => 'evidence']) }}#attach" class="btn btn-outline-dark btn-sm">Attach evidence</a>
                @if ($case->status === \App\Enums\CaseStatus::InProgress)
                    <a href="{{ route('cases.show', $case->id) }}#resolve" class="btn btn-outline-dark btn-sm">Mark Resolved</a>
                @endif
            @endif
            @if ($canPrint)
                <a href="{{ route('cases.print', $case->id) }}" class="btn btn-outline-dark btn-sm">Print my case</a>
            @endif
            @if ($canAssign)
                <a href="#reassign" class="btn btn-outline-dark btn-sm">{{ $case->assigned_to ? 'Reassign' : 'Assign' }}</a>
            @endif
            @if ($canChangeSeverity)
                <a href="#severity" class="btn btn-outline-dark btn-sm">Change severity</a>
            @endif
            @if (! $finished && auth()->user()->can('reports.export'))
                <form method="POST" action="{{ route('reports.store') }}">
                    @csrf
                    <input type="hidden" name="type" value="incident">
                    <input type="hidden" name="case" value="{{ $case->id }}">
                    <button type="submit" class="btn btn-outline-dark btn-sm">Generate incident report</button>
                </form>
            @endif
        </div>

        <p class="small text-body-secondary mb-0">
            @if ($case->acknowledged_at)
                Acknowledged by {{ $acknowledgedBy ?? $case->assignee?->name ?? 'the assignee' }} at {{ $short($case->acknowledged_at) }}
                @if ($case->ack_unit && $case->ack_flag === \App\Enums\TargetFlag::Met)
                    (within the {{ \App\Support\CaseTargetProgress::hyphenated($case) }} target).
                @elseif ($case->ack_flag === \App\Enums\TargetFlag::Breached)
                    (after the acknowledgement target).
                @else
                    .
                @endif
            @elseif ($case->status === \App\Enums\CaseStatus::Open)
                Not acknowledged yet{{ $case->assignee ? '; assigned to '.rtrim($case->assignee->name, '.') : '; waiting for the IT Manager to assign it' }}.
            @endif
            @if ($isAnalyst)
                Assign, change severity and close are not available to this role.
            @endif
            @if (! $canWork && $working && $case->assigned_to !== auth()->id())
                Only the assigned analyst can change this case.
            @endif
        </p>
    </div>
</div>

@if ($review && ! $finished)
    @include('cases.partials.review')
@endif

<div class="row g-3">
    <div class="col-xl-8">
        <ul class="nav nav-tabs mb-3">
            @foreach ($tabs as $key => $label)
                <li class="nav-item">
                    <a class="nav-link{{ $tab === $key ? ' active' : '' }}" @if ($tab === $key) aria-current="page" @endif
                       href="{{ route('cases.show', $key === 'timeline' ? $case->id : [$case->id, 'tab' => $key]) }}">{{ $label }}</a>
                </li>
            @endforeach
        </ul>

        @if ($tab === 'timeline')
            <div class="card mb-3">
                <div class="card-body">
                    <h3 class="card-title mb-3">Investigation timeline</h3>
                    <ul class="timeline mb-3">
                        @foreach ($timeline as $entry)
                            <li>
                                <span class="fw-semibold">{{ $short($entry['at']) }}</span>
                                · {{ $entry['text'] }} · <span class="text-body-secondary">{{ $entry['who'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="small text-body-secondary mb-0">Times are MYT, newest first.</p>

                    @if ($canWork && $working)
                        <form method="POST" action="{{ route('cases.notes.store', $case->id) }}" id="note" class="mt-3">
                            @csrf
                            <label for="body" class="form-label small fw-semibold">Add note or action taken</label>
                            <textarea id="body" name="body" rows="3" maxlength="5000" required
                                      class="form-control form-control-sm mb-2 @error('body') is-invalid @enderror"
                                      placeholder="Internal note (never shown to Client Viewer)" @if ($errors->has('body')) aria-describedby="body-error" @endif>{{ old('body') }}</textarea>
                            <x-field-error name="body" />
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <label for="kind" class="visually-hidden">Type</label>
                                <select id="kind" name="kind" class="form-select form-select-sm w-auto">
                                    <option value="note" @selected(old('kind') !== 'action')>Note</option>
                                    <option value="action" @selected(old('kind') === 'action')>Action taken</option>
                                </select>
                                <button type="submit" class="btn btn-dark btn-sm">Add</button>
                                <span class="small text-body-secondary">Internal note (never shown to Client Viewer). Notes cannot be edited or deleted.</span>
                            </div>
                        </form>
                    @endif
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-body">
                    <h3 class="card-title mb-3">Client data involved?</h3>
                    @if ($canWork && $working)
                        <form method="POST" action="{{ route('cases.client-data', $case->id) }}" class="d-flex flex-wrap align-items-center gap-3 small">
                            @csrf
                            <span class="text-body-secondary">Client data involved</span>
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="radio" name="client_data_involved" id="cdi-yes" value="1" @checked($case->client_data_involved === true)>
                                <label class="form-check-label" for="cdi-yes">Yes</label>
                            </div>
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="radio" name="client_data_involved" id="cdi-no" value="0" @checked($case->client_data_involved === false)>
                                <label class="form-check-label" for="cdi-no">No</label>
                            </div>
                            <button type="submit" class="btn btn-outline-dark btn-sm">Save</button>
                        </form>
                    @else
                        <p class="small mb-0">Client data involved: {{ $case->client_data_involved === null ? 'Not answered yet' : ($case->client_data_involved ? 'Yes' : 'No') }}</p>
                    @endif
                    <p class="small text-body-secondary mt-2 mb-0">Answering Yes flags the case for the IT Manager, who decides on client notification with the CEO.</p>
                </div>
            </div>

            @if ($canWork && $case->status === \App\Enums\CaseStatus::InProgress)
                <div class="card mb-3" id="resolve">
                    <div class="card-body">
                        <h3 class="card-title mb-3">Resolve case (all fields required)</h3>
                        <form method="POST" action="{{ route('cases.resolve', $case->id) }}">
                            @csrf
                            <label for="root_cause" class="form-label small fw-semibold">Root cause</label>
                            <textarea id="root_cause" name="root_cause" rows="2" maxlength="5000" required class="form-control form-control-sm mb-2 @error('root_cause') is-invalid @enderror" @if ($errors->has('root_cause')) aria-describedby="root_cause-error" @endif>{{ old('root_cause', $case->root_cause) }}</textarea>
                            <x-field-error name="root_cause" />
                            <label for="resolution_summary" class="form-label small fw-semibold">Resolution summary (shared with Client Viewer)</label>
                            <textarea id="resolution_summary" name="resolution_summary" rows="2" maxlength="5000" required class="form-control form-control-sm mb-2 @error('resolution_summary') is-invalid @enderror" @if ($errors->has('resolution_summary')) aria-describedby="resolution_summary-error" @endif>{{ old('resolution_summary', $case->resolution_summary) }}</textarea>
                            <x-field-error name="resolution_summary" />
                            <label for="lessons_learned" class="form-label small fw-semibold">Lessons learned</label>
                            <textarea id="lessons_learned" name="lessons_learned" rows="2" maxlength="5000" required class="form-control form-control-sm mb-3 @error('lessons_learned') is-invalid @enderror" @if ($errors->has('lessons_learned')) aria-describedby="lessons_learned-error" @endif>{{ old('lessons_learned', $case->lessons_learned) }}</textarea>
                            <x-field-error name="lessons_learned" />
                            <button type="submit" class="btn btn-dark btn-sm">Set status = Resolved</button>
                        </form>
                    </div>
                </div>
            @endif

            @if ($case->resolved_at && ! $reviewing)
                <div class="card mb-3">
                    <div class="card-body small">
                        <h3 class="card-title mb-3">Resolution</h3>
                        <dl class="mb-0">
                            <dt>Root cause</dt><dd class="text-pre-wrap">{{ $case->root_cause }}</dd>
                            <dt>Resolution summary (shared with Client Viewer)</dt><dd class="text-pre-wrap">{{ $case->resolution_summary }}</dd>
                            <dt>Lessons learned</dt><dd class="text-pre-wrap">{{ $case->lessons_learned }}</dd>
                            <dt>Resolved</dt><dd class="mb-0">{{ $local($case->resolved_at)->format('d M Y H:i') }} MYT by {{ $case->resolvedBy?->name ?? '—' }}</dd>
                        </dl>
                    </div>
                </div>
            @endif

            @if ($defaultSummary !== null)
                <div class="card mb-3" id="client-summary">
                    <div class="card-body small">
                        <h3 class="card-title mb-2">Client summary (shown in the client portal)</h3>
                        <p class="mb-2">{{ $case->client_summary ?? $defaultSummary }}@if ($case->client_summary === null) <span class="text-body-secondary">(default wording)</span>@endif</p>
                        @if ($canEditSummary)
                            <form method="POST" action="{{ route('cases.client-summary', $case->id) }}">
                                @csrf
                                <label for="client_summary_text" class="form-label fw-semibold">Change the wording</label>
                                <div class="field-row">
                                    <input type="text" id="client_summary_text" name="client_summary" maxlength="300" aria-describedby="client-summary-help{{ $errors->has('client_summary') ? ' client_summary_text-error' : '' }}"
                                           value="{{ old('client_summary', $case->client_summary) }}" placeholder="{{ $defaultSummary }}"
                                           class="form-control form-control-sm @error('client_summary') is-invalid @enderror">
                                    <x-field-error name="client_summary" id="client_summary_text" />
                                    <button type="submit" class="btn btn-outline-dark btn-sm">Save</button>
                                </div>
                                <p id="client-summary-help" class="text-body-secondary mt-2 mb-0">The client reads this instead of the case title. Leave out IP addresses, host names, staff names and other clients. Empty brings the default back.</p>
                            </form>
                        @endif
                    </div>
                </div>
            @endif

            @if ($defaultSummary !== null || $clientComments->isNotEmpty())
                <div class="card mb-3" id="client-comments">
                    <div class="card-body small">
                        <h3 class="card-title mb-2">Client comments</h3>
                        @forelse ($clientComments as $comment)
                            <div class="border-bottom py-2">
                                <div><span class="fw-semibold">{{ $local($comment->created_at)->format('d M H:i') }}</span> · {{ $comment->user?->name }}</div>
                                <div class="text-pre-wrap text-break">{{ $comment->body }}</div>
                            </div>
                        @empty
                            <p class="text-body-secondary mb-0">No comments from the client.</p>
                        @endforelse
                    </div>
                </div>
            @endif
        @elseif ($tab === 'alerts')
            <div class="card">
                <div class="card-body">
                    @include('cases.partials.alerts-table')
                </div>
            </div>
        @elseif ($tab === 'evidence')
            <div class="card">
                <div class="card-body">
                    @if ($evidence->isEmpty())
                        <p class="small text-body-secondary">No evidence attached yet.</p>
                    @else
                        <div class="table-responsive">
                            <table aria-label="Evidence files" class="table table-sm align-middle small">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">File</th>
                                        <th scope="col">Size</th>
                                        <th scope="col">SHA-256</th>
                                        <th scope="col">Added (MYT)</th>
                                        <th scope="col">By</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($evidence as $file)
                                        <tr>
                                            <td><a href="{{ route('cases.evidence.download', [$case->id, $file->id]) }}">{{ $file->original_name }}</a></td>
                                            <td class="text-nowrap">{{ \Illuminate\Support\Number::fileSize($file->size, 1) }}</td>
                                            <td class="font-monospace" title="{{ $file->sha256 }}">{{ substr($file->sha256, 0, 16) }}…</td>
                                            <td class="text-nowrap">{{ $local($file->created_at)->format('d M H:i') }}</td>
                                            <td>{{ $file->user?->name }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    <p class="small text-body-secondary">Files always download as attachments and are never opened in the browser. Each download is written to the audit trail.</p>

                    @if ($canWork && $working)
                        <form method="POST" action="{{ route('cases.evidence.store', $case->id) }}" enctype="multipart/form-data" id="attach">
                            @csrf
                            <label for="file" class="form-label small fw-semibold">Attach evidence</label>
                            <div class="field-row">
                                <input type="file" id="file" name="file" required accept=".png,.jpg,.jpeg,.pdf,.txt,.log,.csv"
                                       class="form-control form-control-sm @error('file') is-invalid @enderror" @if ($errors->has('file')) aria-describedby="file-error" @endif>
                                <x-field-error name="file" />
                                <button type="submit" class="btn btn-dark btn-sm">Upload</button>
                            </div>
                            <p class="small text-body-secondary mt-1 mb-0">PNG, JPG, PDF, TXT, LOG or CSV, up to 10 MB each, at most {{ \App\Services\CaseService::MAX_EVIDENCE }} files per case.</p>
                        </form>
                    @endif
                </div>
            </div>
        @else
            <div class="card">
                <div class="card-body">
                    <p class="small text-body-secondary">This case's entries in the hash-chained activity log. They cannot be edited or deleted.</p>
                    <div class="table-responsive">
                        <table aria-label="Audit trail of this case" class="table table-sm align-middle small">
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">Time (MYT)</th>
                                    <th scope="col">User</th>
                                    <th scope="col">Event</th>
                                    <th scope="col">Detail</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($trail as $log)
                                    <tr>
                                        <td class="text-nowrap">{{ $local($log->occurred_at)->format('d M Y H:i:s') }}</td>
                                        <td>{{ $log->user?->name ?? 'System' }}</td>
                                        <td class="font-monospace">{{ $log->event }}</td>
                                        <td>{{ \App\Support\AuditDetail::summarise($log) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="text-body-secondary">No case events yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif
    </div>

    <div class="col-xl-4">
        <div class="card mb-3">
            <div class="card-body small">
                <h3 class="card-title mb-3">Response targets</h3>
                @if ($progress === null)
                    <p class="mb-0 text-body-secondary">{{ in_array($case->status, [\App\Enums\CaseStatus::Merged, \App\Enums\CaseStatus::Dismissed], true) ? 'No running response target: this case was '.$case->status->label().'.' : 'No response target: this case opened before targets existed.' }}</p>
                @else
                    @foreach ($progress as $key => $row)
                        <div class="d-flex flex-wrap gap-2 mb-1">
                            <label for="target-{{ $key }}" class="me-auto">{{ $row->heading }}</label>
                            <span class="fw-semibold @if ($row->breached) text-danger @endif">{{ $row->state }}</span>
                        </div>
                        <span class="clock mb-3 @if ($row->breached) clock-breached @elseif ($row->alarm) clock-near @endif"><progress id="target-{{ $key }}" max="100" value="{{ $row->percent }}">{{ $row->percent }}%</progress></span>
                    @endforeach
                    <p class="text-body-secondary mb-0">The notch marks {{ config('soc.targets.near_percent') }}%, where the case is highlighted; the monitor stops once the case is Resolved or Closed.</p>
                @endif
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-body small">
                <h3 class="card-title mb-3">Case details</h3>
                <dl class="mb-0">
                    <div class="row py-2 border-bottom">
                        <dt class="col-5 fw-normal text-body-secondary">Assigned analyst</dt>
                        <dd class="col-7 mb-0">{{ $case->assignee?->name ?? 'Unassigned' }}</dd>
                    </div>
                    <div class="row py-2 border-bottom">
                        <dt class="col-5 fw-normal text-body-secondary">Assigned by / at</dt>
                        <dd class="col-7 mb-0">{{ $case->assignedBy ? $case->assignedBy->name.' · '.$short($case->assigned_at) : '—' }}</dd>
                    </div>
                    <div class="row py-2 border-bottom">
                        <dt class="col-5 fw-normal text-body-secondary">Client · Assets</dt>
                        <dd class="col-7 mb-0">{{ $case->client?->name ?? 'Internal' }} · {{ $assets->isEmpty() ? '—' : $assets->join(', ') }}</dd>
                    </div>
                    <div class="row py-2 border-bottom">
                        <dt class="col-5 fw-normal text-body-secondary">Severity · Rule</dt>
                        <dd class="col-7 mb-0">{{ $case->severity->label() }}{{ $case->severity_manual ? ' (set by IT Manager)' : '' }} · {{ $case->incident?->rule?->value ?? '—' }}</dd>
                    </div>
                    <div class="row py-2">
                        <dt class="col-5 fw-normal text-body-secondary">Client data involved</dt>
                        <dd class="col-7 mb-0">{{ $case->client_data_involved === null ? 'Not answered yet' : ($case->client_data_involved ? 'Yes' : 'No') }}</dd>
                    </div>
                </dl>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h3 class="card-title mb-3">Linked alerts</h3>
                @include('cases.partials.alerts-table', ['compact' => true])
            </div>
        </div>
    </div>
</div>
@endsection
