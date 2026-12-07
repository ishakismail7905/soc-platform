{{-- Response target of one case: $cell is a CaseTargetCell. The bar is the same clock as on the case page. --}}
<span class="target-cell" title="{{ $cell->hint }}">
    @if ($cell->alarm)
        <span class="target-flag @if ($cell->breached) target-flag-breached @endif">{{ $cell->label }}</span>
        <span class="visually-hidden">{{ $cell->hint }}</span>
    @else
        {{ $cell->label }}
    @endif
    @if ($cell->percent !== null)
        <span class="clock @if ($cell->alarm) clock-near @endif" aria-hidden="true"><progress max="100" value="{{ $cell->percent }}"></progress></span>
    @endif
</span>
