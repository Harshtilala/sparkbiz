<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserApproved
{
    /**
     * Block unapproved users from accessing the inbox or Gmail actions.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('login');
        }

        if (! $user->is_approved) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Your account is pending admin approval.',
                ], 403);
            }

            return redirect()->route('pending-approval');
        }

        return $next($request);
    }
}
