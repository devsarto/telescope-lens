<?php

namespace DevSarto\TelescopeLens\Services\Tracing;

use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * Writes a span into Telescope's queue for the current request, job or command.
 *
 * Telescope has no public way to record an entry of a new type: record() is protected, so
 * this subclass reaches it. Static properties are shared with Telescope, so the span goes
 * through the application's Telescope filters and tags like any other entry and is stored,
 * batched and pruned with them.
 *
 * Telescope keeps entry times to the second, so the timeline orders entries by the order they
 * were queued. A span is queued when it finishes, after what ran inside it; it is moved back
 * to where it started, and it lists the entries queued while it ran, so the timeline can nest
 * them under it exactly.
 */
final class SpanRecorder extends Telescope
{
    public const TYPE = 'span';

    /** Entries listed as a span's children, at most. */
    public const MAX_CHILDREN = 500;

    public static function recording(): bool
    {
        return static::isRecording();
    }

    /** Where the next entry will be queued: the start of a span. */
    public static function position(): int
    {
        return count(static::$entriesQueue);
    }

    /** @param  array<string, mixed>  $content */
    public static function recordSpan(array $content, int $startedAt): void
    {
        $queue = static::$entriesQueue;
        // The queue is emptied when Telescope stores it (a long command, a queue worker
        // between jobs): then nothing queued before the span is left in it.
        $from = $startedAt <= count($queue) ? $startedAt : 0;

        $children = [];
        foreach (array_slice($queue, $from, self::MAX_CHILDREN) as $queued) {
            if ($queued instanceof IncomingEntry) {
                $children[] = $queued->uuid;
            }
        }

        $entry = IncomingEntry::make($content + ['children' => $children]);
        static::record(self::TYPE, $entry);

        // record() appends the entry when the application's filters keep it.
        $last = array_key_last(static::$entriesQueue);
        if ($last !== null && $last > $from && static::$entriesQueue[$last] === $entry) {
            array_pop(static::$entriesQueue);
            array_splice(static::$entriesQueue, $from, 0, [$entry]);
        }
    }
}
