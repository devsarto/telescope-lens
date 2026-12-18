<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use Illuminate\Http\Request;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * Tags each request Telescope records with its route — `route:GET /orders/{order}`, the same
 * method and pattern the Performance tab groups by — so a route's numbers lead to the
 * requests behind them. Telescope stores the URL a request was made to, not its route.
 */
final class RouteTag
{
    public const PREFIX = 'route:';

    private static bool $registered = false;

    /** The tag for a method and route pattern, within Telescope's 255-character tag column. */
    public static function for(string $method, string $route): string
    {
        return mb_substr(self::PREFIX . strtoupper($method) . ' ' . $route, 0, 255);
    }

    /** Once per process: Telescope's tag callbacks are static and survive app rebuilds in tests. */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        Telescope::tag(static function (IncomingEntry $entry): array {
            if ($entry->type !== EntryType::REQUEST) {
                return [];
            }

            try {
                $request = app('request');
                $route   = $request instanceof Request ? $request->route() : null;
            } catch (\Throwable) {
                return [];
            }

            return $route ? [self::for($request->method(), '/' . ltrim((string) $route->uri(), '/'))] : [];
        });
    }
}
