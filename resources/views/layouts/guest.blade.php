<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Sign in') · Ardia Nexus SOC</title>
    @include('layouts.partials.icons')
    @vite(['resources/css/app.scss', 'resources/js/app.js'])
</head>
<body class="d-flex align-items-center min-vh-100 py-4">
    <main class="container auth-container">
        {{-- The sign-in card carries the name itself (wireframe 01). --}}
        @sectionMissing('brand-in-card')
            @include('layouts.partials.brand')
        @endif
        @yield('content')
    </main>
</body>
</html>