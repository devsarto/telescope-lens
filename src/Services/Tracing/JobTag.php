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
 * The same entry also carries `lens:job-run`, the same for every run: "is this entry a job's
 * run" is then a lookup of one exact tag. A `like 'lens:job:%'` cannot use the tag index on
 * SQLite, or on PostgreSQL unless the database's collation is C, and Explore asks it of every
 * page it lists.
 *
 * The job's own entry is tagged with its class when it is queued, `lens:job-class:<class>`,
 * so the Jobs page lists a job's recent runs by index, as Performance does a route's requests.
 */
final class JobTag
{
    public const PREFIX = 'lens:job:';

    /** On the entry that carries a run's tag: every run's, whatever the job and attempt. */
    public const RUN = 'lens:job-run';

    public const CLASS_PREFIX = 'lens:job-class:';

    /** Telescope's own tag, which its JobWatcher adds to a job's entry when the job fails for good. */
    public const FAILED = 'failed';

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

    /** The tags that mark an entry as the run of this attempt. @return list<string> */
    public static function forRun(string $jobUuid, int $attempt): array
    {
        return [self::for($jobUuid, $attempt), self::RUN];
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
