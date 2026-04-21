<?php

namespace DevSarto\TelescopeSarto\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Prevents Telescope from recording any entries (requests, queries, models, logs…)
 * triggered by Telescope Sarto's own routes.
 */
class IgnoreTelescopeRecording
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (class_exists(\Laravel\Telescope\Telescope::class)) {
            try {
                \Laravel\Telescope\Telescope::stopRecording();
            } catch (\Exception $e) {
                // Telescope may not be fully initialized in testing
            }
        }

        return $next($request);
    }

    /**
     * Re-enable recording after the response is sent.
     * Required for long-lived processes (Laravel Octane / Swoole) where the
     * same worker handles multiple requests sequentially.
     */
    public function terminate(Request $request, mixed $response): void
    {
        if (class_exists(\Laravel\Telescope\Telescope::class)) {
            try {
                \Laravel\Telescope\Telescope::startRecording();
            } catch (\Exception $e) {
                // Telescope may not be fully initialized in testing
            }
        }
    }
}
