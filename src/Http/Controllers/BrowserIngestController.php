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
        $app    = (string) $request->attributes->get(AuthorizeBrowserKey::APP);
        $config = $this->registry->browserApps()[$app] ?? null;
        if ($config === null) {
            return response()->json(['error' => 'Unknown key.'], 401);
        }

        // The body is plain text on purpose (no preflight request), so it is read, not negotiated.
        $body   = json_decode((string) $request->getContent(), true);
        $body   = is_array($body) ? $body : [];
        $events = $body['events'] ?? null;
        $max    = max(1, (int) config('telescope-lens.browser.max_events', 20));

        if (! is_array($events) || $events === [] || count($events) > $max) {
            return response()->json(['error' => "Send between 1 and {$max} events in \"events\"."], 422);
        }

        // The ceiling is strict and counts events as received, good or not: a batch that would
        // cross it is refused whole, and gives its share back. Its own budget: a public key must
        // not be able to use up the server-side one.
        $key   = 'telescope-lens:browser-key:' . sha1($app);
        $limit = max(1, (int) config('telescope-lens.browser.rate_limit_key', 600));
        $sent  = count($events);
        if (RateLimiter::increment($key, 60, $sent) > $limit) {
            RateLimiter::decrement($key, 60, $sent);

            return $this->door->limited($key, $request->headers->get('Origin'));
        }

        $environment = $this->environment($app, $config['environments'], $body['environment'] ?? null);
        $release     = BrowserEventNormalizer::release($body['release'] ?? null);
        $agent       = $request->userAgent();

        $normalised = [];
        foreach ($events as $raw) {
            if (($event = $this->normalizer->normalise($raw, $app, $environment, $release, $agent)) !== null) {
                $normalised[] = $event;
            }
        }

        if ($normalised !== []) {
            Bus::dispatch(new RecordBrowserEventsJob($normalised, (bool) $config['alerts']));
        }

        return response()->json(['accepted' => count($normalised), 'rejected' => count($events) - count($normalised)], 202);
    }

    /**
     * Which environment an error is filed under. This application's own pages say nothing the
     * server does not know, so its environment is the server's. The browsers of an application
     * of a monitor may name one of the environments configured for it; anything else, or nothing,
     * is the first of them, and an application with none configured is this monitor's.
     *
     * @param  list<string>  $allowed
     */
    private function environment(string $app, array $allowed, mixed $claimed): string
    {
        $own = (string) app()->environment();
        if ($app === '' || $allowed === []) {
            return $own;
        }

        $claimed = BrowserEventNormalizer::environment($claimed);

        return in_array($claimed, $allowed, true) ? $claimed : (string) $allowed[0];
    }
}
