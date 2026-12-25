<?php

namespace App\Http\Controllers;

use App\Exceptions\GmailReconnectException;
use App\Models\GmailAccount;
use App\Services\GmailService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class GmailController extends Controller
{
    public function __construct(public GmailService $gmailService) {}

    /**
     * Redirect the logged-in user to Google's OAuth 2.0 consent page.
     * A random state value is saved in the session to prevent CSRF attacks.
     */
    public function connect(Request $request): RedirectResponse
    {
        try {
            $state = Str::random(40);
            $request->session()->put('gmail_oauth_state', $state);

            return redirect()->away($this->gmailService->getAuthorizationUrl($state));
        } catch (Throwable $e) {
            return redirect()
                ->route('emails.index')
                ->with('error', $e->getMessage());
        }
    }

    /**
     * Handle Google's OAuth 2.0 callback, verify state, and store encrypted tokens.
     */
    public function callback(Request $request): RedirectResponse
    {
        if ($request->filled('error')) {
            return redirect()
                ->route('emails.index')
                ->with('error', 'Gmail connection was cancelled or denied.');
        }

        $expectedState = (string) $request->session()->pull('gmail_oauth_state', '');
        $returnedState = (string) $request->query('state', '');

        if ($expectedState === '' || $returnedState === '' || ! hash_equals($expectedState, $returnedState)) {
            return redirect()
                ->route('emails.index')
                ->with('error', 'Invalid OAuth state. Please try connecting Gmail again.');
        }

        $code = (string) $request->query('code', '');

        if ($code === '') {
            return redirect()
                ->route('emails.index')
                ->with('error', 'Google did not send an authorization code.');
        }

        try {
            $tokens = $this->gmailService->exchangeCodeForTokens($code);
            $googleEmail = $this->gmailService->getProfileEmail($tokens['access_token']);
            $existingAccount = $request->user()->gmailAccount;

            // Preserve the old refresh token if Google did not return a new one.
            $refreshToken = $tokens['refresh_token'] ?? $existingAccount?->refresh_token;

            GmailAccount::query()->updateOrCreate(
                ['user_id' => $request->user()->id],
                [
                    'google_email' => $googleEmail ?? $existingAccount?->google_email,
                    'access_token' => $tokens['access_token'],
                    'refresh_token' => $refreshToken,
                    'token_expires_at' => now()->addSeconds($tokens['expires_in']),
                    'needs_reconnect' => false,
                ]
            );

            return redirect()
                ->route('emails.index')
                ->with('status', 'Gmail connected successfully'.($googleEmail ? " ({$googleEmail})." : '.'));
        } catch (Throwable $e) {
            return redirect()
                ->route('emails.index')
                ->with('error', $e->getMessage());
        }
    }

    /**
     * Disconnect the user's Gmail account by clearing stored tokens.
     */
    public function disconnect(Request $request): RedirectResponse
    {
        $request->user()->gmailAccount()?->delete();

        return redirect()
            ->route('emails.index')
            ->with('status', 'Gmail disconnected. Stored OAuth tokens were deleted.');
    }

    /**
     * Pull up to 200 emails from Gmail for the chosen date range.
     */
    public function sync(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'range' => ['required', 'in:1,3,6,12,all'],
            'load_more' => ['nullable', 'boolean'],
        ]);

        try {
            $stats = $this->gmailService->syncEmails(
                user: $request->user(),
                range: $validated['range'],
                loadMore: (bool) ($validated['load_more'] ?? false),
            );

            $message = "Synced {$stats['synced']} new email(s)";

            if ($stats['duplicates'] > 0) {
                $message .= " ({$stats['duplicates']} duplicate(s) skipped)";
            }

            if (($stats['failed_fetch'] ?? 0) > 0) {
                $message .= " ({$stats['failed_fetch']} temporarily skipped due to Gmail rate limit)";
            }

            if ($stats['synced'] > 0) {
                $message .= ". AI analyzed {$stats['ai_analyzed']}";

                if ($stats['ai_fallback'] > 0) {
                    $message .= ", {$stats['ai_fallback']} used fallback";
                }
            }

            $message .= '.';

            if ($stats['has_more']) {
                $message .= ' More emails remain in Gmail for this range.';
            }

            return redirect()
                ->route('emails.index', array_filter([
                    'tab' => $request->input('tab', 'all'),
                    'sort' => $request->input('sort', 'newest'),
                    'per_page' => $request->input('per_page'),
                ]))
                ->with('status', $message);
        } catch (GmailReconnectException $e) {
            return redirect()
                ->route('emails.index')
                ->with('reconnect_required', true)
                ->with('error', $e->getMessage());
        } catch (Throwable $e) {
            return redirect()
                ->route('emails.index')
                ->with('error', $e->getMessage());
        }
    }
}
