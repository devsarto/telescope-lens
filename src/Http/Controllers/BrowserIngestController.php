<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use DevSarto\TelescopeLens\Http\Middleware\AuthorizeBrowserKey;
use DevSarto\TelescopeLens\Jobs\RecordBrowserEventsJob;
use DevSarto\TelescopeLens\Services\Browser\BrowserEventNormalizer;
use DevSarto\TelescopeLens\Services\Monitor\AppRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\RateLimiter;

/**
 * POST /api/v1/ingest/errors — errors from a browser, sent by the `@lensErrors` script.
 * AuthorizeBrowserKey has checked the key, the origin and the size by the time this runs.
 */
class BrowserIngestController extends Controller
{
    public function __construct(
        private readonly AppRegistry $registry,
        private readonly BrowserEventNormalizer $normalizer,
        private readonly AuthorizeBrowserKey $door,
    ) {}

    public function errors(Request $request): JsonResponse
    {
        $app = (string) $request->attributes->get(AuthorizeBrowserKey::APP);

        // The body is plain text on purpose (no preflight request), so it is read, not negotiated.
        $body   = json_decode((string) $request->getContent(), true);
        $events = is_array($body) ? ($body['events'] ?? null) : null;
        $max    = max(1, (int) config('telescope-lens.browser.max_events', 20));

        if (! is_array($events) || $events === [] || count($events) > $max) {
            return response()->json(['error' => "Send between 1 and {$max} events in \"events\"."], 422);
        }

        // Its own budget: a public key must not be able to use up the server-side one.
        $key   = 'telescope-lens:browser-key:' . sha1($app);
        $limit = max(1, (int) config('telescope-lens.browser.rate_limit_key', 600));
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return $this->door->limited($key, $request->headers->get('Origin'));
        }
        RateLimiter::increment($key, 60, count($events));

        $environment = mb_substr((string) ($body['environment'] ?? ''), 0, 50) ?: (string) app()->environment();
        $release     = mb_substr((string) ($body['release'] ?? ''), 0, 100) ?: null;
        $agent       = mb_substr((string) $request->userAgent(), 0, 200) ?: null;

        $normalised = [];
        foreach ($events as $raw) {
            if (($event = $this->normalizer->normalise($raw, $app, $environment, $release, $agent)) !== null) {
                $normalised[] = $event;
            }
        }

        if ($normalised !== []) {
            Bus::dispatch(new RecordBrowserEventsJob($normalised, $this->registry->browserApps()[$app]['alerts']));
        }

        return response()->json(['accepted' => count($normalised), 'rejected' => count($events) - count($normalised)], 202);
    }
}
