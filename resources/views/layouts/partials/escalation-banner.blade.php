{{-- In-system escalation (Section 3.5.3.2, wireframe 03, D-2). Only built for users who assign cases. --}}
@if ($escalations)
    <div class="escalation @if ($escalations->anyBreached) escalation-breached @endif" role="status">
        <span class="escalation-title">Escalated to you:</span>
        @foreach ($escalations->items as $item)
            <span data-escalation-case>
                <a href="{{ route('cases.show', $item['id']) }}">{{ $item['reference'] }}</a> ({{ $item['severity'] }}) {{ $item['text'] }}@if ($item['ceo']) · <span class="escalation-ceo">Escalate to CEO</span>@endif
            </span>
        @endforeach
        @if ($escalations->more > 0)
            <a href="{{ route('cases.index', ['target' => 'attention']) }}">+{{ $escalations->more }} more</a>
        @endif
        @if ($escalations->anyCritical)
            <span class="text-body-secondary">Critical escalations are also flagged to the CEO.</span>
        @endif
    </div>
@endif
