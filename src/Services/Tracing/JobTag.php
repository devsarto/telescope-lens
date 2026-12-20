<?php

namespace DevSarto\TelescopeLens\Services\Tracing;

/**
 * Marks the batch an attempt of a queued job ran in: `lens:job:<job entry uuid>:<attempt>`,
 * put on one entry of the worker's batch when it is stored (JobTracer). Telescope keeps the
 * link the other way only, as `updated_batch_id` inside the job's JSON content, and for the
 * last run only; the tag makes "which job, which attempt ran in this batch" and "where did
 * each attempt of this job run" indexed lookups instead of scans of job entries.
 */
final class JobTag
{
    public const PREFIX = 'lens:job:';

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
