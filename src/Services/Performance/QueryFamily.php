<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * Stores each query Telescope records with its family hash — the md5 of its SQL before the
 * bindings, which Telescope keeps in the entry's content but not in its indexed family_hash
 * column — so a pattern on the Queries page opens its statements in Explore by that column.
 *
 * Done from a tag callback, the one hook Telescope runs on every entry before it is stored;
 * it adds no tag.
 */
final class QueryFamily
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        Telescope::tag(static function (IncomingEntry $entry): array {
            if ($entry->type === EntryType::QUERY && $entry->familyHash === null && is_string($entry->content['hash'] ?? null)) {
                $entry->withFamilyHash($entry->content['hash']);
            }

            return [];
        });
    }
}
