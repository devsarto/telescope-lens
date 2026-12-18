<?php

namespace DevSarto\TelescopeLens\Services\Browser;

/**
 * A URL from a browser, reduced to a path that is safe to store: no host, no query string, no
 * fragment, no credentials, and path segments that look like ids or tokens replaced.
 * The SDK does the same before sending; this does it again, because a payload is whatever
 * the sender says it is.
 */
final class UrlScrubber
{
    public static function path(mixed $url, int $max = 500): string
    {
        if (! is_string($url) || $url === '') {
            return '';
        }

        $path = (string) (parse_url(preg_replace('/\s+/', '', $url) ?? '', PHP_URL_PATH) ?? '');
        $path = implode('/', array_map(self::segment(...), explode('/', $path)));

        return mb_substr(mb_scrub($path), 0, $max);
    }

    private static function segment(string $segment): string
    {
        $decoded = rawurldecode($segment);

        return match (true) {
            preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $decoded) === 1,
            preg_match('/^\d{3,}$/', $decoded) === 1,
            str_contains($decoded, '@'),
            // Long mixed token: 20+ URL-safe characters containing a digit (file names have dots).
            preg_match('/^(?=.*\d)[A-Za-z0-9_-]{20,}$/', $decoded) === 1 => ':id',
            default => $segment,
        };
    }
}
