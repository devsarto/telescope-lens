<?php

namespace DevSarto\TelescopeLens\Services\Browser;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * The id that ties a browser error to the request that rendered its page.
 *
 * Telescope names a request's batch only when it stores it, after the page has been sent,
 * so Lens makes its own id: one per request, kept on the request, printed into the page by
 * `@lensErrors` and written on the request's Telescope entry as the tag `lens-req:<id>`.
 */
final class RequestId
{
    public const PREFIX    = 'lens-req:';
    private const ATTRIBUTE = 'telescope-lens.request-id';

    private static bool $registered = false;

    public static function for(Request $request): string
    {
        $id = $request->attributes->get(self::ATTRIBUTE);
        if (! is_string($id)) {
            $request->attributes->set(self::ATTRIBUTE, $id = (string) Str::uuid());
        }

        return $id;
    }

    public static function tag(string $id): string
    {
        return self::PREFIX . $id;
    }

    /** Only what looks like an id is looked up. */
    public static function valid(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1;
    }

    /** Once per process: Telescope's tag callbacks are static (see RouteTag). */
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
                $id = app('request')->attributes->get(self::ATTRIBUTE);
            } catch (\Throwable) {
                return [];
            }

            return is_string($id) ? [self::tag($id)] : [];
        });
    }
}
