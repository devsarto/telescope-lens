<?php

namespace DevSarto\TelescopeLens\Http\Middleware;

use Closure;
use DevSarto\TelescopeLens\Services\Browser\OriginPolicy;
use DevSarto\TelescopeLens\Services\Monitor\AppRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The door of POST /api/v1/ingest/errors. The key is public, so it only says which application
 * a report is for; what keeps strangers out is the list of origins and the limits, in this order:
 * answer a preflight, size, address limit, key, origin. Browsers may read the answer only
 * when the origin is allowed, so the CORS header is set on every response after that point.
 */
final class AuthorizeBrowserKey
{
    public const APP = 'telescope-lens.browser-app';

    public function __construct(
        private readonly AppRegistry $registry,
        private readonly OriginPolicy $origins,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // `?key[]=x` is an array: not a key, and never cast to a string.
        $key    = $request->query('key', '');
        $app    = $this->registry->byPublicKey(is_string($key) ? $key : '');
        $origin = (string) $request->headers->get('Origin', '');

        if ($request->isMethod('OPTIONS')) {
            $allowed = $app !== null && $this->origins->allows($origin, $this->registry->browserApps()[$app]['allowed_origins']);

            return $this->cors(response('', $allowed ? 204 : 403), $allowed ? $origin : null)
                ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type')
                ->header('Access-Control-Max-Age', '600');
        }

        // Counted per address before anything is parsed. Wrong keys and origins count double.
        $ip = 'telescope-lens:browser-ip:' . sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($ip, max(1, (int) config('telescope-lens.browser.rate_limit_ip', 60)))) {
            return $this->limited($ip, $app !== null && $this->origins->allows($origin, $this->registry->browserApps()[$app]['allowed_origins']) ? $origin : null);
        }
        RateLimiter::hit($ip, 60);

        $maxBytes = max(1, (int) config('telescope-lens.monitor.max_payload_kb', 512)) * 1024;
        if ($app === null) {
            RateLimiter::hit($ip, 60);

            return response()->json(['error' => 'Unknown key.'], 401);
        }

        $allowedOrigins = $this->registry->browserApps()[$app]['allowed_origins'];
        if (! $this->origins->allows($origin, $allowedOrigins)) {
            RateLimiter::hit($ip, 60);

            return response()->json(['error' => 'Origin not allowed.'], 403);
        }

        if (strlen((string) $request->getContent()) > $maxBytes) {
            return $this->cors(response()->json(['error' => 'Payload too large.'], 413), $origin);
        }

        $request->attributes->set(self::APP, $app);

        return $this->cors($next($request), $origin);
    }

    public function limited(string $key, ?string $origin): Response
    {
        return $this->cors(response()->json(['error' => 'Too many requests.'], 429), $origin)
            ->header('Retry-After', (string) RateLimiter::availableIn($key));
    }

    private function cors(Response $response, ?string $origin): Response
    {
        $response->headers->set('Vary', 'Origin');
        if ($origin !== null && $origin !== '') {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
        }

        return $response;
    }
}
