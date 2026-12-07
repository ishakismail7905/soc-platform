<table aria-label="Trend" class="table table-sm small">
    <thead class="table-light"><tr><th scope="col">{{ $stepHeading }}</th><th scope="col">Alerts received</th><th scope="col">Incidents opened</th></tr></thead>
    <tbody>
        @foreach ($trend as $step)
            <tr><th scope="row" class="fw-normal">{{ $step['label'] }}</th><td>{{ $step['alerts'] }}</td><td>{{ $step['cases'] }}</td></tr>
        @endforeach
    </tbody>
</table>
