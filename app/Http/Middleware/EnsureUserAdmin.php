<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserAdmin
{
    /**
     * Allow access only to approved admin users.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->is_approved || ! $user->is_admin) {
            abort(403, 'Admin access required.');
        }

        return $next($request);
    }
}
