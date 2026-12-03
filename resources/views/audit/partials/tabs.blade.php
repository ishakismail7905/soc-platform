<ul class="nav nav-tabs mb-3">
    @foreach (['audit.index' => 'User activity log', 'audit.cases' => 'Case audit trail'] as $route => $label)
        <li class="nav-item">
            <a class="nav-link{{ request()->routeIs($route) ? ' active' : '' }}" @if (request()->routeIs($route)) aria-current="page" @endif href="{{ route($route) }}">{{ $label }}</a>
        </li>
    @endforeach
</ul>
