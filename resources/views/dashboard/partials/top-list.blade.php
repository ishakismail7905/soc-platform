@if ($rows)
    <ol class="list-unstyled small mb-0">
        @foreach ($rows as $row)
            <li class="d-flex justify-content-between gap-2 py-1 border-bottom">
                <span class="text-truncate @if ($mono) font-monospace @endif">{{ $row['label'] }}</span>
                <span class="fw-semibold">{{ number_format($row['count']) }}</span>
            </li>
        @endforeach
    </ol>
@else
    <p class="small text-body-secondary mb-0">No alerts in the last 7 days.</p>
@endif
