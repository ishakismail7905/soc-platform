@extends('layouts.app')

@section('section', 'Configuration')
@section('title', 'Correlation Rules')

@section('content')
@include('rules.partials.tabs', ['active' => 'history'])

@php($events = [
    \App\Support\AuditEvent::RULE_UPDATE => 'Rule changed',
    \App\Support\AuditEvent::WHITELIST_ADDED => 'Whitelist entry added',
    \App\Support\AuditEvent::WHITELIST_REMOVED => 'Whitelist entry removed',
])

<div class="card">
    <div class="card-body">
        <h2 class="card-title mb-3">Change history</h2>
        <div class="table-responsive">
            <table aria-label="Change history" class="table table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th scope="col">When (MYT)</th>
                        <th scope="col">Who</th>
                        <th scope="col">Change</th>
                        <th scope="col">Client</th>
                        <th scope="col">Reason</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($logs as $log)
                        @php($p = $log->properties ?? [])
                        <tr>
                            <td class="small text-nowrap">{{ $log->occurred_at->format('d M Y, H:i:s') }} MYT</td>
                            <td class="small">{{ $log->user?->name ?? 'System' }}<div class="text-body-secondary">{{ \App\Enums\Role::tryFrom((string) $log->role)?->label() }}</div></td>
                            <td class="small">
                                <span class="fw-semibold">{{ $events[$log->event] ?? $log->event }}{{ isset($p['rule']) ? ': '.$p['rule'] : '' }}</span>
                                <div>{{ \App\Support\AuditDetail::line(\Illuminate\Support\Arr::except($p, ['reason', 'client_id', 'rule'])) }}</div>
                            </td>
                            <td class="small">{{ $log->event === \App\Support\AuditEvent::RULE_UPDATE ? 'All clients' : ($log->client?->name ?? 'All clients') }}</td>
                            <td class="small">{{ $p['reason'] ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-body-secondary small">No rule or whitelist changes yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $logs->links() }}</div>
    </div>
</div>
@endsection
