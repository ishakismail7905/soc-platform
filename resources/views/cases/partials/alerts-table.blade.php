@if ($alerts->isEmpty())
    <p class="small text-body-secondary mb-0">No alerts are linked to this case.</p>
@else
    <div class="table-responsive">
        <table class="table table-sm align-middle small mb-0">
            <thead class="table-light">
                <tr>
                    <th scope="col">Alert</th>
                    <th scope="col">Time (MYT)</th>
                    <th scope="col">Asset</th>
                    <th scope="col">Severity</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($alerts as $alert)
                    <tr>
                        <td class="font-monospace"><a href="{{ route('alerts.show', $alert->id) }}">{{ $alert->reference() }}</a></td>
                        <td class="text-nowrap">{{ $alert->detected_at->copy()->setTimezone(config('app.timezone'))->format('d M H:i') }}</td>
                        <td>{{ $alert->asset ?? '—' }}</td>
                        <td><span class="badge {{ $alert->severity->badgeClass() }}">{{ $alert->severity->label() }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
