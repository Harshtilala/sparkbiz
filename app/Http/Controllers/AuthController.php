<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class AuthController extends Controller
{
    /**
     * Show the login form.
     */
    public function showLogin(): View
    {
        return view('auth.login');
    }

    /**
     * Authenticate an existing user by email and password.
     */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $credentials['email'] = strtolower(trim($credentials['email']));
        $remember = $request->boolean('remember');

        if (! Auth::attempt($credentials, $remember)) {
            return back()
                ->withInput($request->only('email', 'remember'))
                ->withErrors(['email' => 'Invalid email or password.']);
        }

        $request->session()->regenerate();

        /** @var User $user */
        $user = $request->user();
        $user->syncAdminStatusFromConfig();

        if (! $user->is_approved) {
            return redirect()->route('pending-approval');
        }

        return redirect()->intended(route('emails.index'));
    }

    /**
     * Show the registration form.
     */
    public function showRegister(): View
    {
        return view('auth.register');
    }

    /**
     * Register a new user.
     * Emails listed in ADMIN_EMAILS (.env) are auto-approved as admins.
     */
    public function register(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $email = strtolower(trim($validated['email']));
        /** @var array<int, string> $adminEmails */
        $adminEmails = config('mailmind.admin_emails', []);
        $isAdmin = in_array($email, $adminEmails, true);

        $user = User::query()->create([
            'name' => trim($validated['name']),
            'email' => $email,
            'password' => Hash::make($validated['password']),
            'is_admin' => $isAdmin,
            'is_approved' => $isAdmin,
            'approved_at' => $isAdmin ? now() : null,
        ]);

        Auth::login($user);
        $request->session()->regenerate();

        if (! $user->is_approved) {
            return redirect()->route('pending-approval');
        }

        return redirect()
            ->route('emails.index')
            ->with('status', 'Admin account created and approved automatically.');
    }

    /**
     * Log the user out and clear the session.
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /**
     * Show the pending approval page for newly registered users.
     */
    public function pendingApproval(Request $request): View|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->syncAdminStatusFromConfig();

        if ($user->is_approved) {
            return redirect()->route('emails.index');
        }

        return view('auth.pending', [
            'user' => $user,
        ]);
    }
}
