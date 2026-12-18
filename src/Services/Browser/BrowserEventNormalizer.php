<?php

namespace DevSarto\TelescopeLens\Services\Browser;

use DevSarto\TelescopeLens\Services\Monitor\EventNormalizer;
use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use DevSarto\TelescopeLens\Support\MessageTemplate;

/**
 * Turns what a browser SDK sent into an event the recorder takes: scrubbed again,
 * grouped by a fingerprint made here (a browser has no SHA-1 it can compute at the moment
 * of an error), and shaped like every other event.
 */
final class BrowserEventNormalizer
{
    public function __construct(
        private readonly EventNormalizer $normalizer,
        private readonly Redactor $redactor,
    ) {}

    public function normalise(mixed $raw, string $app, string $environment, ?string $release, ?string $userAgent): ?array
    {
        if (! is_array($raw) || (! is_scalar($raw['message'] ?? null) && ! is_scalar($raw['type'] ?? null))) {
            return null;
        }

        $class   = preg_replace('/[^A-Za-z0-9_.$-]/', '', (string) ($raw['type'] ?? '')) ?: 'Error';
        $class   = mb_substr($class, 0, 100);
        $message = mb_substr($this->redactor->mask(mb_scrub((string) ($raw['message'] ?? ''))), 0, 1000);
        $frames  = $this->frames($raw['frames'] ?? []);
        $page    = UrlScrubber::path($raw['page'] ?? '', 300);
        $source  = in_array($raw['source'] ?? null, ['onerror', 'unhandledrejection', 'inertia', 'vue', 'manual'], true) ? $raw['source'] : 'manual';
        $top     = $frames[0] ?? null;

        // The same bug on every deploy: file names without their content hash, no line numbers
        // (a rebuilt bundle moves them), numbers and ids in the message made into one template.
        $fingerprint = sha1(implode("\n", ['browser', $class, MessageTemplate::of($message), $top ? self::stable($top['file']) : '']));

        $request = is_string($raw['request_id'] ?? null) && RequestId::valid($raw['request_id']) ? strtolower($raw['request_id']) : null;

        $event = $this->normalizer->normalise([
            'id'          => $raw['id'] ?? null,
            'class'       => $class,
            'message'     => $message,
            'fingerprint' => $fingerprint,
            'type'        => 'exception',
            'level'       => 'error',
            'handled'     => false,
            'occurred_at' => $raw['occurred_at'] ?? null,
            'file'        => $top['file'] ?? null,
            'line'        => $top['line'] ?? null,
            'release'     => $release,
            'culprit'     => $page !== '' ? 'browser ' . $page : 'browser',
            'frames'      => $frames,
            'request'     => ['method' => 'GET', 'uri' => $page ?: null, 'user_agent' => $userAgent],
            'tags'        => ['runtime' => 'browser', 'source' => $source],
            'context'     => array_filter(['request_id' => $request, 'page' => $page ?: null]),
        ], $app, $environment);

        return $event === null ? null : $event + ['_request_id' => $request];
    }

    /** @return list<array{file: string, line: ?int, in_app: bool, symbol: ?string}> */
    private function frames(mixed $frames): array
    {
        $out = [];
        foreach (array_slice(is_array($frames) ? $frames : [], 0, 30) as $frame) {
            $file = is_array($frame) ? UrlScrubber::path($frame['file'] ?? '') : '';
            if ($file === '') {
                continue;
            }
            $out[] = [
                'file'   => $file,
                'line'   => isset($frame['line']) && (int) $frame['line'] > 0 ? (int) $frame['line'] : null,
                'in_app' => true,
                'symbol' => isset($frame['fn']) && is_scalar($frame['fn']) ? mb_substr($this->redactor->mask((string) $frame['fn']), 0, 255) : null,
            ];
        }

        return $out;
    }

    /** `/assets/app.3f9c1a7b.js` and `/assets/app-Bx12Zk9q.js` → `/assets/app.js`. */
    private static function stable(string $file): string
    {
        return preg_replace('/[.-][A-Za-z0-9_-]{6,}(?=\.(?:m?js|css)$)/', '', $file) ?? $file;
    }
}
