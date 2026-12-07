@php($code = $rule->code->value)
<div class="card">
    <div class="card-body">
        <h2 class="card-title mb-3">Edit rule: {{ $code }} {{ $rule->code->label() }}</h2>

        @if ($errors->any())
            <div class="alert alert-danger py-2 small" role="alert">
                <ul class="mb-0 ps-3">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('rules.update', $code) }}" novalidate>
            @csrf
            @method('PUT')
            <div class="row g-3 mb-3">
                <div class="col-sm-6">
                    <label for="threshold" class="form-label small fw-semibold">{{ $rule->thresholdField() }}</label>
                    <input id="threshold" name="threshold" type="number" min="{{ $code === 'R2' ? 3 : 2 }}" max="100" required
                           value="{{ old('threshold', $rule->threshold) }}" class="form-control @error('threshold') is-invalid @enderror" @if ($errors->has('threshold')) aria-describedby="threshold-error" @endif>
                    <x-field-error name="threshold" />
                </div>
                <div class="col-sm-6">
                    <label for="window_minutes" class="form-label small fw-semibold">Time window (minutes)</label>
                    <input id="window_minutes" name="window_minutes" type="number" min="1" max="1440" required
                           value="{{ old('window_minutes', $rule->window_minutes) }}" class="form-control @error('window_minutes') is-invalid @enderror" @if ($errors->has('window_minutes')) aria-describedby="window_minutes-error" @endif>
                    <x-field-error name="window_minutes" />
                </div>
                @if ($code === 'R2')
                    <div class="col-sm-6">
                        <label for="escalate_to" class="form-label small fw-semibold">Escalate to on success</label>
                        <select id="escalate_to" name="escalate_to" class="form-select @error('escalate_to') is-invalid @enderror" required @if ($errors->has('escalate_to')) aria-describedby="escalate_to-error" @endif>
                            @foreach ($severities as $s)
                                <option value="{{ $s->value }}" @selected(old('escalate_to', $rule->escalate_to?->value) === $s->value)>{{ ucfirst($s->value) }}</option>
                            @endforeach
                        </select>
                        <x-field-error name="escalate_to" />
                    </div>
                @endif
                <div class="col-sm-6">
                    {{-- Decision D-4: rules are global in Sprint 3; per-client thresholds only if Ardia Nexus asks. --}}
                    <label for="applies_to" class="form-label small fw-semibold">Applies to</label>
                    <input id="applies_to" class="form-control" value="All clients" readonly disabled aria-describedby="applies_to_help">
                    <div id="applies_to_help" class="form-text">Rules apply to every client.</div>
                </div>
            </div>
            <div class="mb-3">
                <label for="reason" class="form-label small fw-semibold">Reason for change (required, audited)</label>
                <input id="reason" name="reason" value="{{ old('reason') }}" class="form-control @error('reason') is-invalid @enderror"
                       maxlength="500" required placeholder="e.g. tuning after false positives on Client B" @if ($errors->has('reason')) aria-describedby="reason-error" @endif>
                <x-field-error name="reason" />
            </div>
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-dark">Save rule</button>
                <a href="{{ route('rules.index') }}" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>
