<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminController extends Controller
{
    /**
     * Display all users so an admin can approve or revoke access.
     */
    public function index(Request $request): View
    {
        $filter = (string) $request->query('filter', 'all');

        $query = User::query()
            ->withCount('emails')
            ->with('gmailAccount:id,user_id,google_email,needs_reconnect')
            ->orderByDesc('is_admin')
            ->orderBy('is_approved')
            ->orderByDesc('created_at');

        if ($filter === 'pending') {
            $query->where('is_approved', false);
        } elseif ($filter === 'approved') {
            $query->where('is_approved', true);
        }

        $counts = [
            'all' => User::query()->count(),
            'pending' => User::query()->where('is_approved', false)->count(),
            'approved' => User::query()->where('is_approved', true)->count(),
        ];

        return view('admin.users', [
            'users' => $query->paginate(20)->withQueryString(),
            'filter' => $filter,
            'counts' => $counts,
        ]);
    }

    /**
     * Approve a user so they can access MailMind.
     */
    public function approve(User $user): RedirectResponse
    {
        if (! $user->is_approved) {
            $user->forceFill([
                'is_approved' => true,
                'approved_at' => now(),
            ])->save();
        }

        return back()->with('status', "Approved {$user->email}.");
    }

    /**
     * Revoke a user's access.
     * Admins cannot revoke themselves or emails configured in ADMIN_EMAILS (.env).
     */
    public function revoke(Request $request, User $user): RedirectResponse
    {
        if ($user->id === $request->user()->id) {
            return back()->with('error', 'You cannot revoke your own account.');
        }

        if ($user->isConfiguredAdmin()) {
            return back()->with('error', 'Cannot revoke an admin email configured in .env (ADMIN_EMAILS).');
        }

        $user->forceFill([
            'is_approved' => false,
            'approved_at' => null,
        ])->save();

        return back()->with('status', "Revoked access for {$user->email}.");
    }
}
