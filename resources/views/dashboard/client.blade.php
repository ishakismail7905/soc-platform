@extends('layouts.app')

{{-- Client portal (wireframe 17, FR-14). $cases and $selected are PortalCase objects: the allow-listed fields only. --}}

@section('section', 'My Organisation')
@section('title', $clientName.' · Security Summary')

@section('content')
@if ($errors->any())
    <div class="alert alert-danger py-2 small" role="alert">{{ $errors->first() }}</div>
@endif

<div class="row row-cols-1 row-cols-md-3 g-3 mb-3">
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary">Open incidents</div>
            <div class="h3 fw-bold mb-0">{{ $tiles['open'] }}</div>
        </div></div>
    </div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary">Resolved this month</div>
            <div class="h3 fw-bold mb-0">{{ $tiles['resolved'] }}</div>
        </div></div>
    </div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="small text-body-secondary">Response targets met</div>
            <div class="h3 fw-bold mb-1">{{ $tiles['targetsMet'] === null ? '—' : $tiles['targetsMet'].'%' }}</div>
            <div class="small text-body-secondary">this month</div>
        </div></div>
    </div>
</div>

<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <h2 class="h6 fw-bold mb-3">Incidents affecting {{ $clientName }}</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle small mb-0">
            <thead class="table-light"><tr>
                <th scope="col">Reference</th><th scope="col">Summary</th><th scope="col">Severity</th>
                <th scope="col">Status</th><th scope="col">Opened</th><th scope="col">Last update</th>
            </tr></thead>
            <tbody>
                @forelse ($cases as $case)
                    <tr @class(['table-active' => $selected?->id === $case->id])>
                        <td class="text-nowrap"><a href="{{ route('dashboard', array_filter(['case' => $case->id, 'page' => $cases->currentPage() > 1 ? $cases->currentPage() : null])) }}#case">{{ $case->reference }}</a></td>
                        <td class="text-break">{{ $case->summary }}</td>
                        <td><span class="badge {{ $case->severity->badgeClass() }}">{{ $case->severity->label() }}</span></td>
                        <td><span class="badge rounded-pill border text-body">{{ $case->status }}</span></td>
                        <td class="text-nowrap">{{ $case->openedAt->format('d M H:i') }}</td>
                        <td class="text-nowrap">{{ $case->lastUpdateAt->format('d M H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-body-secondary">No incidents.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="small text-body-secondary mt-2 mb-0">Times are MYT, newest first. Choose a reference to see its progress.</p>
    @if ($cases->hasPages())
        <div class="mt-3">{{ $cases->links() }}</div>
    @endif
</div></div>

<div class="row g-3">
    @if ($selected)
        <div class="col-xl-8">
            <div class="card border-0 shadow-sm" id="case"><div class="card-body small">
                <div class="d-flex align-items-start gap-2 mb-3">
                    <h2 class="h6 fw-bold mb-0 me-auto text-break">{{ $selected->reference }} · {{ $selected->summary }}</h2>
                    <span class="badge rounded-pill border text-body">{{ $selected->status }}</span>
                </div>
                <ul class="mb-3 ps-3">
                    @foreach ($selected->timeline as $entry)
                        <li class="mb-2"><span class="fw-semibold">{{ $entry['at']->format('d M H:i') }}</span> · {{ $entry['label'] }}</li>
                    @endforeach
                </ul>
                @if ($selected->resolutionSummary !== null)
                    <dl class="row border-bottom pb-2 mb-3">
                        <dt class="col-sm-3 fw-normal text-body-secondary">Resolution summary</dt>
                        <dd class="col-sm-9 mb-0 text-pre-wrap text-break">{{ $selected->resolutionSummary }}</dd>
                    </dl>
                @endif

                @if ($comments !== [])
                    <h3 class="h6 fw-bold mb-2">Comments from your organisation</h3>
                    @foreach ($comments as $comment)
                        <div class="border-bottom py-2">
                            <div><span class="fw-semibold">{{ $comment['at']->format('d M H:i') }}</span> · {{ $comment['who'] }}</div>
                            <div class="text-pre-wrap text-break">{{ $comment['body'] }}</div>
                        </div>
                    @endforeach
                @endif
                @if ($canComment)
                    <form method="POST" action="{{ route('portal.comments.store', $selected->id) }}" class="mt-3">
                        @csrf
                        <label for="body" class="form-label fw-semibold">Add a comment</label>
                        <textarea id="body" name="body" rows="3" maxlength="2000" required placeholder="Write a comment to Ardia Nexus…"
                                  class="form-control form-control-sm mb-2 @error('body') is-invalid @enderror">{{ old('body') }}</textarea>
                        <button type="submit" class="btn btn-dark btn-sm">Send comment</button>
                        <span class="text-body-secondary ms-2">Comments cannot be edited or deleted.</span>
                    </form>
                @endif
            </div></div>
        </div>
    @endif
    <div class="{{ $selected ? 'col-xl-4' : 'col-12' }}">
        <div class="card border-0 shadow-sm"><div class="card-body small">
            <h2 class="h6 fw-bold mb-3">Monthly reports</h2>
            @include('portal.partials.report-list')
            <p><a href="{{ route('portal.reports') }}">Open Monthly Reports</a></p>
            @include('portal.partials.not-shown')
        </div></div>
    </div>
</div>
@endsection
