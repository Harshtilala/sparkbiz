<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'MailMind') - MailMind</title>
    <link rel="stylesheet" href="{{ asset('css/mailmind.css') }}?v={{ filemtime(public_path('css/mailmind.css')) }}">
</head>
<body>
    <header class="topbar">
        <div class="topbar-left">
            <a href="{{ auth()->check() ? route('emails.index') : route('login') }}" class="brand">
                <span class="brand-mark">M</span>
                <span>MailMind</span>
            </a>

            @auth
                @if (auth()->user()->is_approved)
                    <nav class="nav-links">
                        <a href="{{ route('emails.index') }}" class="nav-link {{ request()->routeIs('emails.*') ? 'active' : '' }}">
                            Inbox
                        </a>
                        @if (auth()->user()->is_admin)
                            <a href="{{ route('admin.users.index') }}" class="nav-link {{ request()->routeIs('admin.*') ? 'active' : '' }}">
                                Users
                            </a>
                        @endif
                    </nav>
                @endif
            @endauth
        </div>

        <div class="topbar-right">
            @auth
                <span class="user-email">{{ auth()->user()->email }}</span>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="btn btn-sm">Log out</button>
                </form>
            @else
                <a href="{{ route('login') }}" class="nav-link {{ request()->routeIs('login') ? 'active' : '' }}">Log in</a>
                <a href="{{ route('register') }}" class="btn btn-sm btn-primary">Register</a>
            @endauth
        </div>
    </header>

    <main>
        @yield('content')
    </main>

    @stack('scripts')
</body>
</html>
