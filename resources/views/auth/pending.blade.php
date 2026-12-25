@extends('layouts.app')

@section('title', 'Pending approval')

@section('content')
<div class="container-narrow">
    <div class="card card-pad">
        <h1 class="page-title">Pending approval</h1>
        <p class="page-subtitle">
            Your account (<strong>{{ $user->email }}</strong>) has been created and is waiting for an admin to approve access.
        </p>

        <p class="text-muted" style="font-size: 13px;">
            Once approved, refresh this page or click the button below to open your MailMind inbox.
        </p>

        <div style="display: flex; gap: 10px; margin-top: 18px;">
            <a href="{{ route('pending-approval') }}" class="btn btn-primary">Check again</a>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="btn">Log out</button>
            </form>
        </div>
    </div>
</div>
@endsection
