<?php

namespace DevSarto\TelescopeLens\Services\Browser;

use DevSarto\TelescopeLens\Services\Monitor\EventNormalizer;
use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use DevSarto\TelescopeLens\Support\MessageTemplate;
use Illuminate\Support\Str;

/**
 * Turns what a browser SDK sent into an event the recorder takes. This is the one place the
 * payload is cleaned, before anything is queued or stored: the SDK also cleans, but a request is
 * whatever its sender says it is. Every field that is stored is validated one by one (a field of
 * the wrong type is absent, never cast), scrubbed, and bounded. Events are grouped by a
 * fingerprint made here (a browser has no SHA-1 it can compute at the moment of an error), and
 * shaped like every other event.
 */
final class BrowserEventNormalizer
{
    /** Secrets the shared Redactor does not know by name, kept here so the LLM and alert paths do not change. */
    private const SECRET_KEYS = '/\b(auth(?:orization)?|session(?:id)?|csrf|xsrf|otp|cvv)\b(["\']?\s*[:=]\s*["\']?)(?!\[)[^\s"\',;&}\]]{3,}/i';

    /** A URL inside a text: `scheme://`, or `//host` (protocol-relative), up to a space or a closing quote. */
    private const URL_IN_TEXT = '#(?:[a-z][a-z0-9+.\-]*:)?//[^\s"\'<>)]+#i';

    /** What an SDK sends as an event id; anything else gets one made here. */
    private const EVENT_ID = '/^[A-Za-z0-9_.:-]{8,64}$/';

    public function __construct(
        private readonly EventNormalizer $normalizer,
        private readonly Redactor $redactor,
    ) {}

    /** The environment and release of a request, bounded to what they may contain. */
    public static function environment(mixed $value, string $fallback = ''): string
    {
        $clean = is_string($value) ? mb_substr(preg_replace('/[^A-Za-z0-9_.\-]/', '', $value) ?? '', 0, 50) : '';

        return $clean !== '' ? $clean : $fallback;
    }

    public static function release(mixed $value): ?string
    {
        $clean = is_string($value) ? mb_substr(preg_replace('/[^A-Za-z0-9._+\-\/:~]/', '', $value) ?? '', 0, 100) : '';

        return $clean !== '' ? $clean : null;
    }

    public function normalise(mixed $raw, string $app, string $environment, mixed $release, mixed $userAgent): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $message = is_scalar($raw['message'] ?? null) ? (string) $raw['message'] : null;
        $type    = is_scalar($raw['type'] ?? null) ? (string) $raw['type'] : null;
        if ($message === null && $type === null) {
            return null;
        }

        $class = mb_substr(preg_replace('/[^A-Za-z0-9_.$-]/', '', (string) $type) ?? '', 0, 100) ?: 'Error';
        $message = $this->text((string) $message, 1000);

        $frames = $this->frames($raw['frames'] ?? null);
        if ($frames === null) {
            return null; // Every frame was a browser extension's: not this application's error.
        }

        $page   = UrlScrubber::path($raw['page'] ?? '', 300);
        $source = in_array($raw['source'] ?? null, ['onerror', 'unhandledrejection', 'inertia', 'vue', 'manual'], true) ? $raw['source'] : 'manual';
        $top    = $frames[0] ?? null;

        // The same bug on every deploy: file names without their content hash, no line numbers
        // (a rebuilt bundle moves them), numbers and ids in the message made into one template. The
        // function name tells two errors in one file apart (it is a minifier's, so it may change
        // with a deploy: such a bug is then one issue per deploy).
        $fingerprint = sha1(implode("\n", [
            'browser',
            $class,
            MessageTemplate::of($message),
            $top ? self::stable($top['file']) : '',
            $top && $top['symbol'] !== null ? MessageTemplate::of($top['symbol']) : '',
        ]));

        $request = is_string($raw['request_id'] ?? null) && RequestId::valid($raw['request_id']) ? strtolower($raw['request_id']) : null;

        $event = $this->normalizer->normalise([
            'id'          => $this->id($raw['id'] ?? null, $app),
            'class'       => $class,
            'message'     => $message,
            'fingerprint' => $fingerprint,
            'type'        => 'exception',
            'level'       => 'error',
            'handled'     => false,
            'occurred_at' => is_string($raw['occurred_at'] ?? null) ? $raw['occurred_at'] : null,
            'file'        => $top['file'] ?? null,
            'line'        => $top['line'] ?? null,
            'environment' => self::environment($environment, (string) app()->environment()),
            'release'     => self::release($release),
            'culprit'     => $page !== '' ? 'browser ' . $page : 'browser',
            'frames'      => $frames,
            'request'     => ['method' => 'GET', 'uri' => $page ?: null, 'user_agent' => is_string($userAgent) ? $this->text($userAgent, 200) : null],
            'tags'        => ['runtime' => 'browser', 'source' => $source],
            'context'     => array_filter(['request_id' => $request, 'page' => $page ?: null]),
        ], $app, self::environment($environment, (string) app()->environment()));

        return $event === null ? null : $event + ['_request_id' => $request];
    }

    /**
     * The id an event is counted once by. A browser's own id is kept as it is (masking ids would
     * make different events one), but belongs to the application that sent it and to the browser
     * runtime, so no other application and no server event can use it up.
     */
    private function id(mixed $id, string $app): string
    {
        $id = is_string($id) && preg_match(self::EVENT_ID, $id) === 1 ? $id : (string) Str::uuid();

        return 'br:' . sha1($app . "\n" . $id);
    }

    /** Free text: control characters, URL credentials, queries and fragments, and secrets, out. */
    private function text(string $value, int $max): string
    {
        $value = mb_substr(mb_scrub($value), 0, $max * 4);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';
        $value = preg_replace_callback(self::URL_IN_TEXT, static function (array $m): string {
            $url = preg_replace('/[?#].*$/s', '', $m[0]) ?? '';

            return preg_replace('#^((?:[a-z][a-z0-9+.\-]*:)?//)[^/@]*@#i', '$1', $url) ?? '';
        }, $value) ?? '';

        $value = $this->redactor->mask($value);
        $value = preg_replace(self::SECRET_KEYS, '$1$2[redacted]', $value) ?? '';
        $value = preg_replace('/\b[A-Fa-f0-9]{32,}\b/', '[hex]', $value) ?? '';

        return mb_substr($value, 0, $max);
    }

    /**
     * @return list<array{file: string, line: ?int, in_app: bool, symbol: ?string}>|null
     *         Null when frames were sent and every one of them is a browser extension's.
     */
    private function frames(mixed $frames): ?array
    {
        $out       = [];
        $extension = 0;

        foreach (array_slice(is_array($frames) ? $frames : [], 0, 60) as $frame) {
            if (! is_array($frame)) {
                continue;
            }

            // Before the host is dropped: afterwards an extension's file is any other path.
            if (UrlScrubber::isExtension($frame['file'] ?? null)) {
                $extension++;

                continue;
            }

            $file = UrlScrubber::path($frame['file'] ?? '');
            if ($file === '' || count($out) >= 30) {
                continue;
            }

            $line = $frame['line'] ?? null;
            $out[] = [
                'file'   => $file,
                'line'   => (is_int($line) || (is_string($line) && ctype_digit($line))) && (int) $line > 0 && (int) $line <= 10_000_000 ? (int) $line : null,
                'in_app' => true,
                'symbol' => is_string($frame['fn'] ?? null) && $frame['fn'] !== '' ? mb_substr($this->text($frame['fn'], 255), 0, 255) : null,
            ];
        }

        return $out === [] && $extension > 0 ? null : $out;
    }

    /**
     * `/assets/app.3f9c1a7b.js` and `/assets/app-Bx12Zk9q.js` → `/assets/app.js`. Only what the
     * bundlers actually emit is a hash: 8–32 hex digits with at least one digit (webpack), or 8
     * URL-safe characters with an upper-case letter, a digit or `_` (Vite, Rollup). A word such as
     * `checkout` in `some-feature-checkout.js` is a name and stays. A name that looks like a Rollup
     * hash (`app-UserForm.js`) is taken for one: that costs a merged pair of issues, not a leak.
     */
    private static function stable(string $file): string
    {
        return preg_replace(
            '/[.\-](?:(?=[0-9a-f]*\d)[0-9a-f]{8,32}|(?=[A-Za-z0-9_\-]*[A-Z0-9_])[A-Za-z0-9_\-]{8})(?=\.(?:m?js|cjs|css)$)/',
            '',
            $file,
        ) ?? $file;
    }
}
