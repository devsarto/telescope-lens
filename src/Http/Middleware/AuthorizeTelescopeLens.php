<?php

namespace DevSarto\TelescopeLens\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Checks the 'viewTelescopeLens' gate (or whichever gate is configured).
 * Answers 403 (JSON for API calls, the application's 403 page otherwise) when
 * the visitor is not authorised. It does not redirect to a login page: add your
 * own `auth` middleware to `telescope-lens.route.middleware` for that.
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
