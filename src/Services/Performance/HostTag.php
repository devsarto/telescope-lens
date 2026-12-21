<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * Tags each outgoing HTTP call Telescope records with its host — `host:api.stripe.com`, the
 * same host the Outbound HTTP page groups by — so a host's numbers lead to the calls behind
 * them by an indexed tag, not a search of every call's URL.
 */
final class HostTag
{
    public const PREFIX = 'host:';

    private static bool $registered = false;

    public static function for(string $host): string
    {
        return mb_substr(self::PREFIX . $host, 0, 255);
    }

    /** A call's host, with its port when not the scheme's own: `api.stripe.com`, `localhost:8025`. */
    public static function hostOf(string $url): string
    {
        $parts = parse_url($url) ?: [];
        $host  = strtolower((string) ($parts['host'] ?? 'unknown'));

        return isset($parts['port']) ? "{$host}:{$parts['port']}" : $host;
    }

    /** Once per process: Telescope's tag callbacks are static and survive app rebuilds in tests. */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        Telescope::tag(static function (IncomingEntry $entry): array {
            // Lens's own calls are not counted on the page (PerformanceRecorder::outside()): not tagged either.
            return $entry->type === EntryType::CLIENT_REQUEST && is_string($entry->content['uri'] ?? null) && ! PerformanceRecorder::paused()
                ? [self::for(self::hostOf($entry->content['uri']))]
                : [];
        });
    }
}
