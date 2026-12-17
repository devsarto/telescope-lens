<?php

namespace DevSarto\TelescopeLens\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Viewing issues and changing them can be two different permissions:
 * with `authorization.manage_gate` set, the routes that change something,
 * or start a paid AI call, also need that gate.
 */
class AuthorizeIssueChanges
{
    public function handle(Request $request, Closure $next)
    {
        $gate = (string) config('telescope-lens.authorization.manage_gate', '');

        if ($gate !== '' && ! Gate::check($gate)) {
            return response()->json(['error' => 'You can view issues, but changing them or running AI analysis needs more access.'], 403);
        }

        return $next($request);
    }
}
