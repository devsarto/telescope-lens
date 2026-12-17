<?php

namespace DevSarto\TelescopeLens\Support;

use Carbon\Carbon;

/**
 * Database times as ISO 8601 with an offset. Telescope and Lens store `Y-m-d H:i:s` in
 * the app's timezone; without an offset a browser reads that as its own local time.
 */
final class Timestamp
{
    public static function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value, config('app.timezone'))->toIso8601String();
        } catch (\Throwable) {
            return (string) $value;
        }
    }
}
