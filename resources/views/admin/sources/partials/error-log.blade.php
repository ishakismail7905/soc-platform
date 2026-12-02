<div class="card border-0 shadow-sm mt-3">
    <div class="card-body">
        <div class="d-flex align-items-center mb-3">
            <h2 class="h6 fw-bold mb-0 me-auto">Ingestion error log</h2>
            <form method="GET" action="{{ route('sources.index') }}" class="d-flex align-items-center gap-2">
                <label for="period" class="small text-body-secondary">Filter</label>
                <select id="period" name="period" class="form-select form-select-sm w-auto">
                    @foreach (['24h' => 'Last 24 h', '7d' => 'Last 7 days', '30d' => 'Last 30 days'] as $value => $label)
                        <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-sm btn-outline-secondary">Apply</button>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Time (MYT)</th>
                        <th scope="col">Channel</th>
                        <th scope="col">Source / file</th>
                        <th scope="col">HTTP</th>
                        <th scope="col">Reason</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($errorLines as $line)
                        <tr>
                            <td class="small text-nowrap">{{ $line['time']->format('d M H:i:s') }}</td>
                            <td class="small">{{ $line['channel'] }}</td>
                            <td class="small text-break">{{ $line['where'] }}</td>
                            <td class="small">{{ $line['http'] }}</td>
                            <td class="small">{{ $line['reason'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="small text-body-secondary">No rejected alerts in this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="small text-body-secondary mt-2 mb-0">
            Every refused request, file and alert is logged (FR-1). Refused values are never stored or shown: they may hold
            attacker text, personal data or a secret typed into the wrong field.
        </p>
    </div>
</div>
