<?php

namespace DevSarto\TelescopeLens\Support;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reads a Telescope job entry's content, in the shape Telescope's JobWatcher writes it:
 * `name` (the job's display name), `status`, `connection`, `queue`, `tries`, `timeout`,
 * `data`, and once it failed `exception` as {message, trace, line, line_preview}.
 *
 * It also reads the attempts Lens records on the entry (JobTracer). Telescope merges an
 * update into the content key by key, so each attempt is written under its own key,
 * `lens_attempt_<n>`: attempts recorded by different workers, in any order, never overwrite
 * each other, and no attempt needs the stored entry read first. The first MAX_ATTEMPTS are
 * kept, and after them only the latest (`lens_attempt_last`): how a job that was tried many
 * times ended is always on record.
 */
final class JobContent
{
    public const ATTEMPT_PREFIX = 'lens_attempt_';

    /** Attempts kept per job under their own key; of the later ones, the latest is kept. */
    public const MAX_ATTEMPTS = 10;

    /** The key of the latest attempt past MAX_ATTEMPTS: each one replaces the one before. */
    public const LAST_ATTEMPT = self::ATTEMPT_PREFIX . 'last';

    /** The job class or display name. Older shapes (and other tools) used `displayName` or `job`. */
    public static function name(array $content): ?string
    {
        foreach (['name', 'displayName', 'job'] as $key) {
            if (is_string($content[$key] ?? null) && $content[$key] !== '') {
                return $content[$key];
            }
        }

        return null;
    }

    /** Why the job failed: Telescope stores the exception as an array; older entries as a string. */
    public static function failureMessage(array $content): ?string
    {
        $exception = $content['exception'] ?? null;
        $message   = is_array($exception) ? ($exception['message'] ?? null) : $exception;

        return is_string($message) && $message !== '' ? $message : null;
    }

    /**
     * A queue's name as Telescope records it on the job's entry. SQS hands a worker the queue's
     * URL (`https://sqs.…/123456789012/orders`): its name is the last part.
     */
    public static function queueName(?string $queue): string
    {
        $queue = (string) $queue;

        return str_contains($queue, '://') ? (string) substr(strrchr(rtrim($queue, '/'), '/') ?: $queue, 1) : $queue;
    }

    /**
     * The change that records one attempt: under its own key up to MAX_ATTEMPTS, then under
     * LAST_ATTEMPT, where a later attempt replaces it.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, array<string, mixed>>
     */
    public static function attemptChange(int $attempt, array $record): array
    {
        if ($attempt < 1) {
            return [];
        }
        $key = $attempt <= self::MAX_ATTEMPTS ? self::ATTEMPT_PREFIX . $attempt : self::LAST_ATTEMPT;

        return [$key => ['attempt' => $attempt] + $record];
    }

    /** The number of the job's latest attempt on record; 0 when it has not run. */
    public static function lastAttempt(array $content): int
    {
        return max(0, (int) ($content['attempt'] ?? 0), ...array_column(self::attempts($content), 'attempt'));
    }

    /**
     * The recorded attempts, first to last. An attempt after a release waited from the end of
     * the one before plus its backoff; that wait is worked out here, as no single worker knows both.
     *
     * @return list<array<string, mixed>>
     */
    public static function attempts(array $content): array
    {
        $attempts = [];
        foreach ($content as $key => $record) {
            if (is_string($key) && str_starts_with($key, self::ATTEMPT_PREFIX) && is_array($record) && is_int($record['attempt'] ?? null)) {
                $attempts[$record['attempt']] = $record;
            }
        }
        ksort($attempts);
        $attempts = array_values($attempts);

        foreach ($attempts as $i => $attempt) {
            if (array_key_exists('wait_ms', $attempt) && $attempt['wait_ms'] !== null) {
                continue;
            }
            $before = $attempts[$i - 1] ?? null;
            $attempts[$i]['wait_ms'] = $before !== null && $before['attempt'] === $attempt['attempt'] - 1
                ? self::waitAfterRelease($before, $attempt)
                : null;
        }

        return $attempts;
    }

    /** How long the last recorded attempt waited on the queue, when known. */
    public static function queueWaitMs(array $content): ?float
    {
        $attempts = self::attempts($content);
        $last     = end($attempts);

        return $last === false || ! isset($last['wait_ms']) ? null : (float) $last['wait_ms'];
    }

    /** @param array<string, mixed> $released  @param array<string, mixed> $next */
    private static function waitAfterRelease(array $released, array $next): ?float
    {
        if (($released['outcome'] ?? null) !== 'released' || ! isset($released['backoff_s'], $released['duration_ms'], $released['started_at'], $next['started_at'])) {
            return null;
        }

        try {
            $availableAt = (float) Carbon::parse($released['started_at'])->format('U.u')
                + (float) $released['duration_ms'] / 1000
                + (int) $released['backoff_s'];

            return max(0.0, round(((float) Carbon::parse($next['started_at'])->format('U.u') - $availableAt) * 1000, 1));
        } catch (Throwable) {
            return null;
        }
    }
}
