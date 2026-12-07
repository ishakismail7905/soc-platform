@if ($alerts->isEmpty())
    <p class="small text-body-secondary mb-0">No alerts are linked to this case.</p>
@else
    <div class="table-responsive">
        <table aria-label="Linked alerts" class="table table-sm align-middle small mb-0">
            <thead class="table-light">
                <tr>
                    <th scope="col">Alert</th>
                    <th scope="col">Time (MYT)</th>
                    @unless ($compact ?? false)<th scope="col">Asset</th>@endunless
                    <th scope="col">Severity</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($alerts as $alert)
                    <tr>
                        <td class="font-monospace text-nowrap"><a href="{{ route('alerts.show', $alert->id) }}">{{ $alert->reference() }}</a></td>
                        <td class="text-nowrap">{{ $alert->detected_at->copy()->setTimezone(config('app.timezone'))->format('d M H:i') }}</td>
                        @unless ($compact ?? false)<td>{{ $alert->asset ?? '—' }}</td>@endunless
                        <td><span class="badge {{ $alert->severity->badgeClass() }}">{{ $alert->severity->label() }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
