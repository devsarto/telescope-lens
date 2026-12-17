<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use DevSarto\TelescopeLens\Support\LensLog;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\Monitor\AppMonitor;
use DevSarto\TelescopeLens\Services\Monitor\AppRegistry;
use DevSarto\TelescopeLens\Services\Monitor\EventNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Monitor mode: where agents send their events and heartbeats.
 *
 * These routes are not part of the dashboard. They have no session and no CSRF
 * token; the bearer token of the sending application is the only way in, and
 * it also decides which application the data is filed under.
 */
class IngestController extends Controller
{
    public function __construct(
        private readonly AppRegistry     $registry,
        private readonly EventNormalizer $normalizer,
        private readonly AppMonitor      $monitor,
    ) {}

    public function events(Request $request, IssueRecorder $recorder): JsonResponse
    {
        if (($app = $this->authenticate($request)) instanceof JsonResponse) {
            return $app;
        }

        $events = $request->json('events');
        if (! is_array($events) || $events === [] || count($events) > 100) {
            return response()->json(['error' => 'Send between 1 and 100 events in "events".'], 422);
        }

        // Counted per event, so a burst of large batches is limited like a burst of small ones.
        $limit = max(1, (int) config('telescope-lens.monitor.rate_limit', 600));
        $key   = 'telescope-lens:ingest:' . $app;
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return response()->json(['error' => 'Too many events.'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($key));
        }
        RateLimiter::increment($key, 60, count($events));

        $environment = mb_substr((string) $request->json('environment', 'production'), 0, 50) ?: 'production';
        $alerts      = $this->registry->all()[$app]['alerts'] ?? true;
        $accepted    = 0;
        $rejected    = 0;

        foreach ($events as $raw) {
            $event = $this->normalizer->normalise($raw, $app, $environment);
            if ($event === null) {
                $rejected++;
                continue;
            }

            try {
                // An agent retries what it could not confirm; the event id makes that safe.
                $recorder->recordEvent($event, alert: $alerts, dedupe: true);
                $accepted++;
            } catch (\Throwable $e) {
                LensLog::warning('ingest could not record an event', ['exception' => $e->getMessage()]);

                // Events before this one were recorded. The agent sends the whole batch again,
                // and their event ids, already marked as seen, keep them from being counted twice.
                return response()->json(['error' => 'Storage is not available.'], 503);
            }
        }

        $this->quietly(fn () => $this->monitor->seen($app, $environment, heartbeat: false));

        return response()->json(['accepted' => $accepted, 'rejected' => $rejected], 202);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        if (($app = $this->authenticate($request)) instanceof JsonResponse) {
            return $app;
        }

        $environment = mb_substr((string) $request->json('environment', 'production'), 0, 50) ?: 'production';

        try {
            $this->monitor->seen($app, $environment, [
                'release' => $request->json('release'),
                'url'     => $request->json('url'),
            ]);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Storage is not available.'], 503);
        }

        return response()->json(['ok' => true]);
    }

    /** The application name the token belongs to, or the response that refuses the request. */
    private function authenticate(Request $request): string|JsonResponse
    {
        $maxBytes = max(1, (int) config('telescope-lens.monitor.max_payload_kb', 512)) * 1024;
        if (strlen((string) $request->getContent()) > $maxBytes) {
            return response()->json(['error' => 'Payload too large.'], 413);
        }

        // Wrong tokens are limited by address, so guessing one is slow.
        $guard = 'telescope-lens:ingest-auth:' . sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($guard, 30)) {
            return response()->json(['error' => 'Too many attempts.'], 429);
        }

        $app = $this->registry->byToken($request->bearerToken());
        if ($app === null) {
            RateLimiter::hit($guard, 300);

            return response()->json(['error' => 'Unknown token.'], 401);
        }

        return $app;
    }

    private function quietly(\Closure $callback): void
    {
        try {
            $callback();
        } catch (\Throwable) {
        }
    }
}
