<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use Illuminate\Support\Carbon;

/**
 * The period a report covers, counted in the hourly buckets the rollups are kept in: the last
 * `$hours` buckets, the running hour included. One definition for every report, so a count on
 * one page and the rows behind it on another cover the same hours.
 */
final class Period
{
    public const MAX_HOURS = 24 * 30;

    public static function hours(int $hours): int
    {
        return max(1, min($hours, self::MAX_HOURS));
    }

    /** The start of the period's first hour. */
    public static function since(int $hours): Carbon
    {
        return now()->startOfHour()->subHours(self::hours($hours) - 1);
    }
}
