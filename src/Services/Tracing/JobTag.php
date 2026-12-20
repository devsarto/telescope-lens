<?php

namespace DevSarto\TelescopeLens\Services\Tracing;

use DevSarto\TelescopeLens\Support\JobContent;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * Marks the batch an attempt of a queued job ran in: `lens:job:<job entry uuid>:<attempt>`,
 * put on one entry of the worker's batch when it is stored (JobTracer). Telescope keeps the
 * link the other way only, as `updated_batch_id` inside the job's JSON content, and for the
 * last run only; the tag makes "which job, which attempt ran in this batch" and "where did
 * each attempt of this job run" indexed lookups instead of scans of job entries.
 *
 * The job's own entry is tagged with its class when it is queued, `lens:job-class:<class>`,
 * so the Jobs page lists a job's recent runs by index, as Performance does a route's requests.
 */
final class JobTag
{
    public const PREFIX = 'lens:job:';

    public const CLASS_PREFIX = 'lens:job-class:';

    private static bool $registered = false;

    /** The tag of a job class, within Telescope's 255-character tag column. */
    public static function forClass(string $name): string
    {
        return mb_substr(self::CLASS_PREFIX . $name, 0, 255);
    }

    /** Once per process: Telescope's tag callbacks are static and survive app rebuilds in tests. */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        Telescope::tag(static function (IncomingEntry $entry): array {
            $name = $entry->type === EntryType::JOB ? JobContent::name($entry->content) : null;

            return $name !== null ? [self::forClass($name)] : [];
        });
    }

    public static function for(string $jobUuid, int $attempt): string
    {
        return self::PREFIX . $jobUuid . ':' . $attempt;
    }

    /** What every tag of the job's runs starts with. */
    public static function prefixFor(string $jobUuid): string
    {
        return self::PREFIX . $jobUuid . ':';
    }

    /** @return array{0: string, 1: int}|null  [job entry uuid, attempt] */
    public static function parse(string $tag): ?array
    {
        if (! str_starts_with($tag, self::PREFIX)) {
            return null;
        }
        $rest  = substr($tag, strlen(self::PREFIX));
        $colon = strrpos($rest, ':');
        if ($colon === false || $colon === 0 || ! ctype_digit(substr($rest, $colon + 1))) {
            return null;
        }

        return [substr($rest, 0, $colon), (int) substr($rest, $colon + 1)];
    }
}
