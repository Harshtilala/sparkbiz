@extends('layouts.app')

@section('title', 'Log in')

@section('content')
<div class="container-narrow">
    <div class="card card-pad">
        <h1 class="page-title">Log in to MailMind</h1>
        <p class="page-subtitle">Sign in with your account email and password.</p>

        @if (session('status'))
            <div class="alert alert-success">{{ session('status') }}</div>
        @endif

        <form method="POST" action="{{ route('login') }}">
            @csrf

            <div class="form-group">
                <label class="form-label" for="email">Email</label>
                <input
                    id="email"
                    type="email"
                    name="email"
                    value="{{ old('email') }}"
                    class="form-input"
                    required
                    autofocus
                    autocomplete="email"
                >
                @error('email')
                    <div class="form-error">{{ $message }}</div>
                @enderror
            </div>

            <div class="form-group">
                <label class="form-label" for="password">Password</label>
                <input
                    id="password"
                    type="password"
                    name="password"
                    class="form-input"
                    required
                    autocomplete="current-password"
                >
                @error('password')
                    <div class="form-error">{{ $message }}</div>
                @enderror
            </div>

            <div class="form-group">
                <label class="checkbox-row">
                    <input type="checkbox" name="remember" value="1" {{ old('remember') ? 'checked' : '' }}>
                    <span>Remember me</span>
                </label>
            </div>

            <button type="submit" class="btn btn-primary btn-lg">Log in</button>
        </form>

        <p class="text-muted text-center mt-4" style="font-size: 13px; margin-bottom: 0;">
            No account yet? <a href="{{ route('register') }}">Create one</a>
        </p>
    </div>
</div>
@endsection
