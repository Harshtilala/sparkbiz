@extends('layouts.app')

@section('title', 'User approvals')

@section('content')
<div class="container">
    <div style="margin-bottom: 14px;">
        <h1 class="page-title">User approvals</h1>
        <p class="page-subtitle" style="margin-bottom: 0;">Approve or revoke user access. Admin emails listed in <code>ADMIN_EMAILS</code> (.env) are auto-approved.</p>
    </div>

    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    @if (session('error'))
        <div class="alert alert-error">{{ session('error') }}</div>
    @endif

    <div class="card">
        <div class="tabs">
            <a href="{{ route('admin.users.index', ['filter' => 'all']) }}" class="tab {{ $filter === 'all' ? 'active' : '' }}">
                All <span class="tab-count">{{ $counts['all'] }}</span>
            </a>
            <a href="{{ route('admin.users.index', ['filter' => 'pending']) }}" class="tab {{ $filter === 'pending' ? 'active' : '' }}">
                Pending <span class="tab-count">{{ $counts['pending'] }}</span>
            </a>
            <a href="{{ route('admin.users.index', ['filter' => 'approved']) }}" class="tab {{ $filter === 'approved' ? 'active' : '' }}">
                Approved <span class="tab-count">{{ $counts['approved'] }}</span>
            </a>
        </div>

        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Gmail</th>
                        <th>Synced emails</th>
                        <th>Joined</th>
                        <th style="text-align: right;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($users as $user)
                        <tr>
                            <td><strong>{{ $user->name }}</strong></td>
                            <td>{{ $user->email }}</td>
                            <td>
                                @if ($user->is_admin)
                                    <span class="badge badge-admin">Admin</span>
                                @else
                                    <span class="badge badge-neutral">User</span>
                                @endif
                            </td>
                            <td>
                                @if ($user->is_approved)
                                    <span class="badge badge-approved">Approved</span>
                                @else
                                    <span class="badge badge-pending">Pending</span>
                                @endif
                            </td>
                            <td class="text-muted">
                                @if ($user->gmailAccount)
                                    {{ $user->gmailAccount->google_email ?? 'Connected' }}
                                    @if ($user->gmailAccount->needs_reconnect)
                                        <span class="badge badge-high" style="margin-left: 4px;">Expired</span>
                                    @endif
                                @else
                                    Not connected
                                @endif
                            </td>
                            <td>{{ $user->emails_count }}</td>
                            <td class="text-muted">{{ $user->created_at?->format('M j, Y') }}</td>
                            <td style="text-align: right; white-space: nowrap;">
                                @if ($user->isConfiguredAdmin())
                                    <span class="text-muted" style="font-size: 12px;">Locked (.env)</span>
                                @elseif ($user->id === auth()->id())
                                    <span class="text-muted" style="font-size: 12px;">You</span>
                                @elseif ($user->is_approved)
                                    <form method="POST" action="{{ route('admin.users.revoke', $user) }}" style="display: inline;">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-danger">Revoke</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('admin.users.approve', $user) }}" style="display: inline;">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-primary">Approve</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted" style="padding: 28px;">
                                No users match this filter.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($users->hasPages())
            <div class="pagination-bar">
                <span>Showing {{ $users->firstItem() }}–{{ $users->lastItem() }} of {{ $users->total() }}</span>
                <div class="pagination-links">
                    @if ($users->previousPageUrl())
                        <a href="{{ $users->previousPageUrl() }}" class="btn btn-sm">Previous</a>
                    @endif
                    @if ($users->nextPageUrl())
                        <a href="{{ $users->nextPageUrl() }}" class="btn btn-sm">Next</a>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>
@endsection
