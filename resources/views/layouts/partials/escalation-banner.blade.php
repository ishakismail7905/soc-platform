{{-- In-system escalation (Section 3.5.3.2, wireframe 03, D-2). Only built for users who assign cases. --}}
@if ($escalations)
    <div class="alert {{ $escalations->anyBreached ? 'alert-danger' : 'alert-warning' }} py-2 small" role="status">
        <strong>Escalated to you:</strong>
        @foreach ($escalations->items as $item)
            <span data-escalation-case>
                <a class="alert-link" href="{{ route('cases.show', $item['id']) }}">{{ $item['reference'] }}</a> ({{ $item['severity'] }}) {{ $item['text'] }}@if ($item['ceo']) <span class="badge text-bg-danger">Escalate to CEO</span>@endif
            </span>@if (! $loop->last) · @endif
        @endforeach
        @if ($escalations->more > 0)
            · <a class="alert-link" href="{{ route('cases.index', ['target' => 'attention']) }}">+{{ $escalations->more }} more</a>
        @endif
        @if ($escalations->anyCritical)
            <span class="d-block d-sm-inline">Critical escalations are also flagged to the CEO.</span>
        @endif
    </div>
@endif
