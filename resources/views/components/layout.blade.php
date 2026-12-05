@props(['title'])
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} | Neobank</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('images/neobank-icon.svg') }}">
    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    @auth
        <header class="top-bar">
            <div class="site-width top-bar-inner">
                <img class="brand-logo" src="{{ asset('images/neobank.svg') }}" width="178" height="44" alt="Neobank">
                <nav class="main-nav" aria-label="Main navigation">
                    @if (auth()->user()->role === \App\Enums\UserRole::Ops)
                        <a href="{{ route('ops.home') }}" @if (request()->routeIs('ops.home')) aria-current="page" @endif>Ops home</a>
                        <a href="{{ route('ops.events.index') }}" @if (request()->routeIs('ops.events.index')) aria-current="page" @endif>Event inbox</a>
                        <a href="{{ route('ops.reconciliation.index') }}" @if (request()->routeIs('ops.reconciliation.index')) aria-current="page" @endif>Reconciliation</a>
                        <a href="{{ route('ops.sandbox.show') }}" @if (request()->routeIs('ops.sandbox.show')) aria-current="page" @endif>Sandbox console</a>
                        <a href="{{ route('ops.demo-clock.show') }}" @if (request()->routeIs('ops.demo-clock.show')) aria-current="page" @endif>Demo clock</a>
                    @else
                        <a href="{{ route('owner.dashboard') }}" @if (request()->routeIs('owner.dashboard')) aria-current="page" @endif>Dashboard</a>
                    @endif
                </nav>
                <form class="profile-bar" method="POST" action="{{ route('logout') }}">
                    @csrf
                    <span class="note">{{ auth()->user()->name }} ({{ auth()->user()->role->value }})</span>
                    <button class="button-secondary" type="submit">Log out</button>
                </form>
            </div>
        </header>
    @endauth

    <main class="@auth site-width page @else guest-page @endauth">
        <div class="@auth page-content @else auth-card card @endauth">
            <div class="page-heading">
                @guest
                    <img class="brand-logo auth-logo" src="{{ asset('images/neobank.svg') }}" width="178" height="44" alt="Neobank">
                @endguest
                <p class="badge sandbox-badge">Sandbox demo. No real money.</p>
                <h1>{{ $title }}</h1>
            </div>
            @if (session('status'))
                <p role="status">{{ session('status') }}</p>
            @endif
            {{ $slot }}
        </div>
    </main>
</body>
</html>
