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
    /** Schemes whose "path" is the content itself, or code: never stored. */
    private const OPAQUE = '/^(?:data|blob|javascript|about|file|filesystem):/i';

    /** Browser extensions run in pages that are not the application's. */
    public const EXTENSION = '/^(?:chrome|moz|safari(?:-web)?|ms-browser|edge)-extension:/i';

    public static function isExtension(mixed $url): bool
    {
        return is_string($url) && preg_match(self::EXTENSION, ltrim($url)) === 1;
    }

    public static function path(mixed $url, int $max = 500): string
    {
        if (! is_string($url) || $url === '') {
            return '';
        }

        $url = preg_replace('/\s+/', '', $url) ?? '';
        if (preg_match(self::OPAQUE, $url) === 1) {
            return '';
        }

        // Everything after the first `?` or `#` goes, and so does a scheme, `//host` (a
        // protocol-relative URL) and the credentials before an `@` in the authority.
        $url  = preg_replace('/[?#].*$/s', '', $url) ?? '';
        $path = preg_replace('#^(?:[a-z][a-z0-9+.\-]*:)?//[^/]*#i', '', $url) ?? '';
        $path = (string) (parse_url($path, PHP_URL_PATH) ?? $path);
        $path = implode('/', array_map(self::segment(...), explode('/', $path)));

        return mb_substr(mb_scrub($path), 0, $max);
    }

    private static function segment(string $segment): string
    {
        // Decoded twice: `%253F` is a `?` somebody encoded to get past a filter.
        $decoded = rawurldecode(rawurldecode($segment));

        return match (true) {
            preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $decoded) === 1,
            preg_match('/^\d{3,}$/', $decoded) === 1,
            // A query string, fragment, credentials or key=value pair smuggled into one segment.
            preg_match('/[?#@=;]/', $decoded) === 1,
            // A JWT, or a long hex string.
            preg_match('/^eyJ[\w-]+\.[\w-]+\.[\w-]*$/', $decoded) === 1,
            preg_match('/^[0-9a-f]{32,}$/i', $decoded) === 1,
            // Long mixed token: 20+ URL-safe characters containing a digit (file names have dots).
            preg_match('/^(?=.*\d)[A-Za-z0-9_-]{20,}$/', $decoded) === 1 => ':id',
            default => $segment,
        };
    }
}
