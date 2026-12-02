<ul class="nav nav-tabs mb-3">
    @foreach (['rules' => ['rules.index', 'Correlation rules'], 'whitelist' => ['rules.whitelist', 'Whitelist / suppression'], 'history' => ['rules.history', 'Change history']] as $key => [$route, $label])
        <li class="nav-item">
            <a class="nav-link{{ $active === $key ? ' active fw-semibold' : '' }}" @if ($active === $key) aria-current="page" @endif
               href="{{ route($route) }}">{{ $label }}</a>
        </li>
    @endforeach
</ul>

@if (session('status'))
    <div class="alert alert-success py-2 small" role="status">{{ session('status') }}</div>
@endif
