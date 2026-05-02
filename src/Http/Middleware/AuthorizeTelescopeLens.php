<?php

namespace DevSarto\TelescopeLens\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Checks the 'viewTelescopeLens' gate (or whichever gate is configured).
 * Returns a 403 JSON response for API routes, or redirects to login for
 * browser requests, when the authenticated user is not authorised.
 *
 * Mirrors the approach used by Laravel Telescope's Authorize middleware.
 */
class AuthorizeTelescopeLens
{
    public function handle(Request $request, Closure $next): mixed
    {
        $gateName = config('telescope-lens.authorization.gate', 'viewTelescopeLens');

        // If the gate is explicitly disabled (null or empty string), allow through (opt-in trust)
        if (empty($gateName)) {
            return $next($request);
        }

        // In local / testing environments allow through without a logged-in user
        if (app()->environment('local', 'testing')) {
            return $next($request);
        }

        if (!Gate::check($gateName)) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            abort(403);
        }

        return $next($request);
    }
}
