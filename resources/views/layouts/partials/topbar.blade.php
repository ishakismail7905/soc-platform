@php($user = auth()->user())
<header class="app-topbar bg-white border-bottom d-flex align-items-center gap-3 px-3 px-lg-4 py-2">
    <button class="btn btn-sm btn-outline-secondary d-lg-none" type="button"
            data-bs-toggle="offcanvas" data-bs-target="#appSidebar" aria-controls="appSidebar">Menu</button>

    <div class="me-auto">
        <div class="text-body-secondary small">@yield('section')</div>
        <h1 class="h5 fw-bold mb-0">@yield('title')</h1>
    </div>

    @if ($clientChip)
        {{-- "Client: All" chip (D-6): narrows this dashboard to one client. POST with CSRF; checked again on the server. --}}
        <div class="dropdown">
            <button class="btn btn-sm btn-light border rounded-pill dropdown-toggle small" type="button"
                    data-bs-toggle="dropdown" aria-expanded="false">Client: {{ $clientChip['current']?->name ?? 'All' }}</button>
            <form method="POST" action="{{ route('dashboard.client-filter') }}" class="dropdown-menu dropdown-menu-end small m-0">
                @csrf
                <button type="submit" name="client_id" value="" class="dropdown-item @if (! $clientChip['current']) active @endif">All clients</button>
                @foreach ($clientChip['clients'] as $chipClient)
                    <button type="submit" name="client_id" value="{{ $chipClient->id }}"
                            class="dropdown-item @if ($clientChip['current']?->id === $chipClient->id) active @endif">{{ $chipClient->name }}</button>
                @endforeach
            </form>
        </div>
    @endif

    <span class="badge rounded-pill border bg-light text-body fw-normal d-none d-md-inline-block">{{ $user->role?->label() ?? 'No role' }} · {{ $user->clientScopeLabel() }}</span>
    <span class="small text-body-secondary d-none d-md-inline">{{ now()->format('d M Y, H:i') }} MYT</span>
    <span class="avatar" aria-hidden="true">{{ $user->initials() }}</span>

    <form method="POST" action="{{ route('logout') }}" class="m-0">
        @csrf
        <button type="submit" class="btn btn-link btn-sm text-body-secondary text-decoration-none">Log out</button>
    </form>
</header>