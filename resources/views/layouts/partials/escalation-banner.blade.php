{{-- In-system escalation (Section 3.5.3.2, wireframe 03, D-2). Only built for users who assign cases.
     The dashboard names the cases; every other page gets one line, so the banner never pushes the work down. --}}
@if ($escalations)
    <div class="escalation @if ($escalations->breached) escalation-breached @endif" role="status">
        <span class="escalation-title">Escalated to you:@unless (request()->routeIs('dashboard')) {{ collect([$escalations->breached ? $escalations->breached.' breached' : null, $escalations->near ? $escalations->near.' near target' : null])->filter()->join(', ') }}@endunless</span>
        @if (request()->routeIs('dashboard'))
            @foreach ($escalations->items as $item)
                <span data-escalation-case>
                    <a href="{{ route('cases.show', $item['id']) }}">{{ $item['reference'] }}</a> ({{ $item['severity'] }}) {{ $item['text'] }}@if ($item['ceo']) · <span class="escalation-ceo">Escalate to CEO</span>@endif
                </span>
            @endforeach
            @if ($escalations->more > 0)
                <a href="{{ route('cases.index', ['target' => 'attention']) }}">+{{ $escalations->more }} more</a>
            @endif
            @if ($escalations->critical)
                <span class="text-body-secondary">Critical escalations are also flagged to the CEO.</span>
            @endif
        @else
            @if ($escalations->critical)
                <span class="escalation-ceo">{{ $escalations->critical }} Critical, escalate to CEO</span>
            @endif
            <a href="{{ route('cases.index', ['target' => 'attention']) }}">View cases</a>
        @endif
    </div>
@endif
