<?php

namespace DevSarto\TelescopeLens\Http\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

trait EnforcesRateLimit
{
    /** Returns a 429 response when the bucket's limit is exceeded, null to proceed. */
    protected function enforceRateLimit(Request $request, string $bucket, ?int $maxAttemptsOverride = null): ?JsonResponse
    {
        $userId = $request->user()?->id ?? 'guest';
        $key = "telescope-lens:{$bucket}:{$userId}:{$request->ip()}";
        $maxAttempts = $maxAttemptsOverride
            ?? config("telescope-lens.rate_limit.{$bucket}")
            ?? config('telescope-lens.rate_limit.default', 120);

        if (!RateLimiter::attempt($key, (int) $maxAttempts, fn () => true, (int) (config('telescope-lens.rate_limit.per_minutes', 1) * 60))) {
            return response()->json(['error' => 'Rate limit exceeded'], 429);
        }
        return null;
    }
}
