{{-- IT Manager review, wireframe 12: close or return, client notification, reopen, reassign and severity. --}}
@php($clientData = $case->client_data_involved === null ? 'Not answered yet' : ($case->client_data_involved ? 'Yes' : 'No'))
<div class="row g-3 mb-3">
    @if ($reviewing)
        <div class="col-xl-8">
            @if ($lateAlerts > 0)
                <div class="alert alert-warning small" role="alert">
                    {{ $lateAlerts }} {{ Str::plural('alert', $lateAlerts) }} joined this case after it was resolved.
                    <a href="{{ route('cases.show', [$case->id, 'tab' => 'alerts']) }}" class="alert-link">Check them before closing.</a>
                </div>
            @endif
            <div class="card mb-3">
                <div class="card-body small">
                    <h3 class="card-title mb-3">Resolution submitted by analyst</h3>
                    <dl class="mb-0">
                        <div class="row py-2 border-bottom">
                            <dt class="col-sm-3 fw-normal text-body-secondary">Root cause</dt>
                            <dd class="col-sm-9 mb-0 text-pre-wrap">{{ $case->root_cause }}</dd>
                        </div>
                        <div class="row py-2 border-bottom">
                            <dt class="col-sm-3 fw-normal text-body-secondary">Resolution summary</dt>
                            <dd class="col-sm-9 mb-0 text-pre-wrap">{{ $case->resolution_summary }}</dd>
                        </div>
                        <div class="row py-2 border-bottom">
                            <dt class="col-sm-3 fw-normal text-body-secondary">Lessons learned</dt>
                            <dd class="col-sm-9 mb-0 text-pre-wrap">{{ $case->lessons_learned }}</dd>
                        </div>
                        <div class="row py-2">
                            <dt class="col-sm-3 fw-normal text-body-secondary">Resolved</dt>
                            <dd class="col-sm-9 mb-0">{{ $local($case->resolved_at)->format('d M Y H:i') }} MYT by {{ $case->resolvedBy?->name ?? '—' }} · waiting for review</dd>
                        </div>
                    </dl>
                </div>
            </div>

            <div class="card">
                <div class="card-body small">
                    <h3 class="card-title mb-3">Resolution accepted?</h3>
                    <form method="POST" action="{{ route('cases.return', $case->id) }}">
                        @csrf
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <button type="submit" formaction="{{ route('cases.close', $case->id) }}" class="btn btn-dark btn-sm">Yes, close case (status = Closed)</button>
                            <button type="submit" class="btn btn-outline-dark btn-sm">No, return to analyst</button>
                        </div>
                        <label for="comment" class="form-label fw-semibold">Comment for analyst (required when returning)</label>
                        <textarea id="comment" name="comment" rows="2" maxlength="5000"
                                  class="form-control form-control-sm @error('comment') is-invalid @enderror"
                                  placeholder="e.g. confirm no other hosts were scanned" @if ($errors->has('comment')) aria-describedby="comment-error" @endif>{{ old('comment') }}</textarea>
                        <x-field-error name="comment" />
                        <p class="text-body-secondary mt-2 mb-0">Returning sends the case back to the analyst's investigation step (status In Progress). The comment is kept as a case note.</p>
                    </form>
                </div>
            </div>
        </div>
    @endif

    <div class="{{ $reviewing ? 'col-xl-4' : 'col-12' }}"><div @class(['review-grid' => ! $reviewing])>
        @if ($canClose)
            <div class="card mb-3">
                <div class="card-body small">
                    <h3 class="card-title mb-3">Client notification</h3>
                    <dl class="mb-2">
                        <div class="row py-2 border-bottom">
                            <dt class="col-5 fw-normal text-body-secondary">Client data involved</dt>
                            <dd class="col-7 mb-0">{{ $clientData }} (set by analyst)</dd>
                        </div>
                        <div class="row py-2 border-bottom">
                            <dt class="col-5 fw-normal text-body-secondary">Client notified</dt>
                            <dd class="col-7 mb-0">
                                @if ($case->client_notified_at)
                                    Yes · {{ $local($case->client_notified_at)->format('d M Y H:i') }} MYT
                                    <span class="text-body-secondary">(recorded by {{ $case->clientNotifiedBy?->name ?? '—' }})</span>
                                @else
                                    Not recorded
                                @endif
                            </dd>
                        </div>
                    </dl>
                    @if ($case->client_data_involved === true)
                        <form method="POST" action="{{ route('cases.client-notified', $case->id) }}" class="mb-2">
                            @csrf
                            <label for="notified_at" class="form-label fw-semibold">Date and time the client was notified (MYT)</label>
                            <div class="d-flex gap-2">
                                <input type="datetime-local" id="notified_at" name="notified_at" required
                                       max="{{ now()->setTimezone(config('app.timezone'))->format('Y-m-d\TH:i') }}"
                                       value="{{ old('notified_at', $local($case->client_notified_at)?->format('Y-m-d\TH:i')) }}"
                                       class="form-control form-control-sm @error('notified_at') is-invalid @enderror" @if ($errors->has('notified_at')) aria-describedby="notified_at-error" @endif>
                                <x-field-error name="notified_at" />
                                <button type="submit" class="btn btn-outline-dark btn-sm text-nowrap">{{ $case->client_notified_at ? 'Correct time' : 'Record' }}</button>
                            </div>
                        </form>
                    @endif
                    <p class="text-body-secondary mb-0">When the analyst marks client data involved, the IT Manager and CEO decide on notification, and the IT Manager records the time here.</p>
                </div>
            </div>
        @endif

        @if ($canClose && $case->status === \App\Enums\CaseStatus::Closed)
            <div class="card mb-3">
                <div class="card-body small">
                    <h3 class="card-title mb-3">After closing: reopen</h3>
                    <p class="text-body-secondary">
                        Closed {{ $case->closed_at ? $local($case->closed_at)->format('d M Y H:i').' MYT' : '' }}{{ $case->closedBy ? ' by '.$case->closedBy->name : '' }}.
                        If the issue recurs later, Reopen sets status = Open and the case returns to assignment with fresh response targets.
                    </p>
                    <form method="POST" action="{{ route('cases.reopen', $case->id) }}">
                        @csrf
                        <button type="submit" class="btn btn-outline-dark btn-sm">Reopen case</button>
                    </form>
                </div>
            </div>
        @endif

        @if ($canAssign)
            <div class="card mb-3" id="reassign">
                <div class="card-body small">
                    <h3 class="card-title mb-3">{{ $case->assigned_to ? 'Reassign' : 'Assign' }}</h3>
                    <form method="POST" action="{{ route('cases.assign', $case->id) }}" class="field-row">
                        @csrf
                        <label for="assignee_id" class="visually-hidden">Assign {{ $case->reference() }} to</label>
                        <select id="assignee_id" name="assignee_id" class="form-select form-select-sm @error('assignee_id') is-invalid @enderror" required @if ($errors->has('assignee_id')) aria-describedby="assignee_id-error" @endif>
                            <option value="">{{ $case->assignee ? $case->assignee->name.' (current)' : 'Choose an analyst' }}</option>
                            @foreach ($assignees as $person)
                                @continue($person->id === $case->assigned_to)
                                <option value="{{ $person->id }}">{{ $person->name }}</option>
                            @endforeach
                        </select>
                        <x-field-error name="assignee_id" />
                        <button type="submit" class="btn btn-dark btn-sm">{{ $case->assigned_to ? 'Reassign' : 'Assign' }}</button>
                    </form>
                </div>
            </div>
        @endif

        @if ($canChangeSeverity)
            <div class="card mb-3" id="severity">
                <div class="card-body small">
                    <h3 class="card-title mb-3">Change severity</h3>
                    <form method="POST" action="{{ route('cases.severity', $case->id) }}">
                        @csrf
                        <label for="severity-select" class="form-label fw-semibold">Severity</label>
                        <select id="severity-select" name="severity" class="form-select form-select-sm mb-2 @error('severity') is-invalid @enderror" @if ($errors->has('severity')) aria-describedby="severity-select-error" @endif>
                            @foreach ($severities as $option)
                                <option value="{{ $option->value }}" @selected(old('severity', $case->severity->value) === $option->value)>{{ $option->label() }}</option>
                            @endforeach
                        </select>
                        <x-field-error name="severity" id="severity-select" />
                        <label for="reason" class="form-label fw-semibold">Reason (required)</label>
                        <input type="text" id="reason" name="reason" maxlength="500" required value="{{ old('reason') }}"
                               class="form-control form-control-sm mb-2 @error('reason') is-invalid @enderror" @if ($errors->has('reason')) aria-describedby="reason-error" @endif>
                        <x-field-error name="reason" />
                        <button type="submit" class="btn btn-outline-dark btn-sm">Save severity</button>
                    </form>
                    <p class="text-body-secondary mt-2 mb-0">Response targets are worked out again from when the timers started. Correlation no longer changes this case's severity afterwards.</p>
                </div>
            </div>
        @endif
    </div></div>
</div>
