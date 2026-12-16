<?php

namespace DevSarto\TelescopeLens\Services\Issues;

/**
 * One pass of `issues:backfill` over Telescope's history: what was already counted.
 *
 * The first time a run meets an issue it freezes the span the issue covered before
 * the run started, first to last occurrence. Entries inside that span were counted
 * already (by live capture or an earlier run); entries outside it are new history.
 * Freezing matters: the run itself moves first_seen_at back as it counts older
 * entries, and comparing against the moving value would skip all but the oldest.
 */
final class BackfillRun
{
    /** @var array<int, array{first: string, last: string}> */
    private array $spans = [];

    /**
     * @param  object  $issue  The issue row (id, first_seen_at, last_seen_at).
     * @param  \Closure(): bool  $recorded  Does the issue already hold this very entry?
     *                                      Asked for entries at or after its newest one.
     */
    public function alreadyCounted(object $issue, string $occurredAt, \Closure $recorded): bool
    {
        $span = $this->spans[(int) $issue->id] ??= [
            'first' => (string) $issue->first_seen_at,
            'last'  => (string) $issue->last_seen_at,
        ];

        // Older than anything the issue held: history this pass is adding.
        if ($occurredAt < $span['first']) {
            return false;
        }

        // At or after the newest counted occurrence: live capture may have recorded this
        // very entry while the pass was running. Only the entry itself can say; its row
        // is recent, so trimming has not removed it.
        if ($occurredAt >= $span['last']) {
            return $recorded();
        }

        return true;
    }
}
