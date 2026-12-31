<?php

namespace DevSarto\TelescopeLens\Services\Issues;

use DevSarto\TelescopeLens\Support\LensLog;
use Carbon\Carbon;
use DevSarto\TelescopeLens\Services\Alerts\AlertDispatcher;
use DevSarto\TelescopeLens\Services\Issues\Capture\Capturer;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\DB;

/**
 * Groups events into persistent issues.
 *
 * `recordEvent()` is the one way in. It takes a normalised event (see
 * Capture\EventBuilder) and does nothing but database work, so it runs the same
 * in the application that raised the event and on a monitor server that only
 * received it. Filtering and scrubbing have already happened where the event
 * was captured.
 */
class IssueRecorder
{
    use UsesTelescopeDatabase;

    public const STATUS_UNRESOLVED = 'unresolved';
    public const STATUS_RESOLVED   = 'resolved';
    public const STATUS_IGNORED    = 'ignored';

    public const STATUSES = [self::STATUS_UNRESOLVED, self::STATUS_RESOLVED, self::STATUS_IGNORED];

    public function __construct(
        private readonly AlertDispatcher $alerts,
    ) {}

    /**
     * Records the exceptions of one Telescope batch in this application's own database.
     * Used to replay history (backfill); live capture goes through Capture\Capturer.
     *
     * @param  array<int, object>  $entries  Entries of one Telescope batch, in the
     *                                       normalised shape built by the service provider
     *                                       (uuid, type, content as JSON or array, batch_id, created_at).
     * @param  bool  $alert     False when replaying history (backfill): count, but stay silent.
     * @param  bool|BackfillRun  $backfill  Replaying stored entries: skip ones already counted. Pass
     *                                       one BackfillRun for a whole pass over history; true
     *                                       treats this call as a pass of its own.
     * @return int   Number of occurrences recorded.
     */
    public function record(array $entries, bool $alert = true, bool|BackfillRun|null $backfill = false): int
    {
        $backfill = self::backfillRun($backfill);

        if (! config('telescope-lens.issues.enabled', true)) {
            return 0;
        }

        $recorded = 0;
        try {
            foreach (app(Capturer::class)->eventsFromBatch($entries, replay: $backfill !== null) as $event) {
                try {
                    $recorded += $this->recordEvent($event, $alert, $backfill) ? 1 : 0;
                } catch (\Throwable $e) {
                    LensLog::warning('failed to record issue', [
                        'exception' => $e->getMessage(),
                        'class'     => get_class($e),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            LensLog::warning('issue recorder failed', ['exception' => $e->getMessage()]);
        }

        return $recorded;
    }

    /**
     * @param  array  $event     A normalised event.
     * @param  bool   $alert     False when replaying history: count, but stay silent.
     * @param  bool|BackfillRun  $backfill  Replaying stored Telescope entries: skip ones already counted.
     * @param  bool   $dedupe    True when the event came by a route that can deliver twice (the
     *                           spool, an agent's retry): an id seen before is accepted and not counted.
     * @return bool   True when the event is counted (or was already). False when there was nothing to record.
     *
     * @throws \Throwable  Only when nothing was counted, so the caller can safely retry later.
     */
    public function recordEvent(array $event, bool $alert = true, bool|BackfillRun|null $backfill = false, bool $dedupe = false): bool
    {
        $backfill = self::backfillRun($backfill);

        $class       = mb_substr((string) ($event['class'] ?? ''), 0, 255);
        $fingerprint = (string) ($event['fingerprint'] ?? '');

        if ($class === '' || preg_match('/^[a-f0-9]{40}$/', $fingerprint) !== 1) {
            return false;
        }

        $eventId = mb_substr((string) ($event['id'] ?? ''), 0, 64);

        if ($dedupe && $eventId !== '') {
            try {
                return $this->recordOnce($event, $class, $fingerprint, $eventId, $alert, $backfill);
            } catch (\Throwable $e) {
                // Nothing of the failed attempt was kept. A failure that comes again, in a detail row or in
                // a best-effort write that PostgreSQL turns into an aborted transaction, must not block the
                // delivery for ever: record it as before the transaction, where a counted event is accepted.
                LensLog::warning('event not recorded in one transaction, trying without', ['exception' => $e->getMessage()]);

                return $this->recordWithReceipt($event, $class, $fingerprint, $eventId, $alert, $backfill);
            }
        }

        $counted = false;

        // Ordinary capture: nothing here is a delivery that can come twice.
        try {
            return $this->store($event, $class, $fingerprint, $eventId, $alert, $backfill, $counted);
        } catch (\Throwable $e) {
            if ($counted) {
                // The occurrence is in; only a detail row failed. Retrying would count it twice.
                LensLog::warning('issue counted, detail not stored', ['exception' => $e->getMessage()]);

                return true;
            }

            throw $e;
        }
    }

    /** A delivery that can come twice, without a transaction: the receipt first, then the count. */
    private function recordWithReceipt(array $event, string $class, string $fingerprint, string $eventId, bool $alert, ?BackfillRun $backfill): bool
    {
        $marked = $this->telescopeQuery('telescope_lens_seen_events')
            ->insertOrIgnore(['event_id' => $eventId, 'seen_at' => now()->toDateTimeString()]) === 1;

        if (! $marked) {
            return true;
        }

        $counted = false;

        try {
            $stored = $this->store($event, $class, $fingerprint, $eventId, $alert, $backfill, $counted);
        } catch (\Throwable $e) {
            if ($counted) {
                // The occurrence is in; only a detail row failed. Retrying would count it twice.
                LensLog::warning('issue counted, detail not stored', ['exception' => $e->getMessage()]);

                return true;
            }

            $this->forgetSeen($eventId);

            throw $e;
        }

        // Nothing was recorded: a later delivery of the same event must still be able to count it.
        if (! $stored) {
            $this->forgetSeen($eventId);
        }

        return $stored;
    }

    /**
     * A delivery that can come twice: the receipt of its id and everything it counts are written
     * in one transaction on the Telescope connection, so a failure leaves neither (a retry then
     * counts it once) and two deliveries of one id cannot both count (the second waits for the
     * first's receipt, then finds it). Alerts and tickets wait until the commit: they talk to the
     * outside world and must not tell of an occurrence that was rolled back.
     */
    private function recordOnce(array $event, string $class, string $fingerprint, string $eventId, bool $alert, ?BackfillRun $backfill): bool
    {
        $this->afterCommit = [];

        try {
            $stored = DB::connection($this->getTelescopeConnection())->transaction(function () use ($event, $class, $fingerprint, $eventId, $alert, $backfill) {
                $received = $this->telescopeQuery('telescope_lens_seen_events')
                    ->insertOrIgnore(['event_id' => $eventId, 'seen_at' => now()->toDateTimeString()]) === 1;

                if (! $received) {
                    return null;
                }

                $counted = false;
                $stored  = $this->store($event, $class, $fingerprint, $eventId, $alert, $backfill, $counted);

                // Nothing was recorded: a later delivery of the same event must still be able to count it.
                if (! $stored) {
                    $this->forgetSeen($eventId);
                }

                return $stored;
            });

            $deferred = $this->afterCommit;
        } finally {
            $this->afterCommit = null;
        }

        // Already seen: accepted, not counted again.
        if ($stored === null) {
            return true;
        }

        foreach ($deferred as $send) {
            try {
                $send();
            } catch (\Throwable $e) {
                // The occurrence is counted and committed; a failed alert is not a reason to count it again.
                LensLog::warning('alert after a recorded event failed', ['exception' => $e->getMessage()]);
            }
        }

        return $stored;
    }

    /** @var list<\Closure>|null  Set while an event is recorded in a transaction: what waits for its commit. */
    private ?array $afterCommit = null;

    /** Runs now, or after the commit of the event being recorded. */
    private function whenCommitted(\Closure $send): void
    {
        if ($this->afterCommit === null) {
            $send();

            return;
        }

        $this->afterCommit[] = $send;
    }

    private static function backfillRun(bool|BackfillRun|null $backfill): ?BackfillRun
    {
        return $backfill === true ? new BackfillRun() : ($backfill ?: null);
    }

    private function forgetSeen(string $eventId): void
    {
        try {
            $this->telescopeQuery('telescope_lens_seen_events')->where('event_id', $eventId)->delete();
        } catch (\Throwable) {
            // The database is gone; the id stays marked and this one event is lost on retry.
        }
    }

    /** Drops the oldest events of an issue beyond the configured cap. */
    public function trimEvents(int $issueId): int
    {
        $keep   = max(1, (int) config('telescope-lens.issues.max_events_per_issue', 50));
        $cutoff = $this->telescopeQuery('telescope_lens_issue_events')
            ->where('issue_id', $issueId)
            ->orderByDesc('id')
            ->skip($keep)
            ->take(1)
            ->value('id');

        if ($cutoff === null) {
            return 0;
        }

        return $this->telescopeQuery('telescope_lens_issue_events')
            ->where('issue_id', $issueId)
            ->where('id', '<=', $cutoff)
            ->delete();
    }

    private function store(array $event, string $class, string $fingerprint, string $eventId, bool $alert, ?BackfillRun $backfill, bool &$counted): bool
    {
        $app         = mb_substr((string) ($event['app'] ?? ''), 0, 100);
        $environment = mb_substr((string) ($event['environment'] ?? '') ?: (string) app()->environment(), 0, 50);
        $occurredAt  = $this->timestamp($event['occurred_at'] ?? null);
        $release     = isset($event['release']) ? mb_substr((string) $event['release'], 0, 100) ?: null : null;
        $culprit     = isset($event['culprit']) ? mb_substr((string) $event['culprit'], 0, 255) ?: null : null;
        $userKey     = isset($event['user_key']) ? mb_substr((string) $event['user_key'], 0, 100) ?: null : null;
        $message     = mb_substr((string) ($event['message'] ?? ''), 0, 2000);
        $uuid        = mb_substr((string) ($event['entry_uuid'] ?? ''), 0, 36);
        $batchId     = isset($event['batch_id']) ? mb_substr((string) $event['batch_id'], 0, 36) ?: null : null;
        $type        = mb_substr((string) ($event['type'] ?? 'exception'), 0, 20);
        $level       = mb_substr((string) ($event['level'] ?? 'error'), 0, 20);
        $handled     = isset($event['handled']) ? (bool) $event['handled'] : null;
        $tags        = $this->tags($event['tags'] ?? []);
        $now         = now()->toDateTimeString();

        // The same code in two applications is two issues: on a monitor the application's
        // name is part of what identifies one.
        if ($app !== '') {
            $fingerprint = sha1($app . "\n" . $fingerprint);
        }

        $sample = json_encode(
            $this->buildSample($event, $class, $message, $occurredAt, $release, $culprit, $userKey, $tags),
            JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
        );

        $mutable = [
            'message'         => $message,
            'file'            => isset($event['file']) ? mb_substr((string) $event['file'], 0, 500) ?: null : null,
            'line'            => isset($event['line']) && (int) $event['line'] > 0 ? (int) $event['line'] : null,
            'culprit'         => $culprit,
            'level'           => $level,
            'handled'         => $handled,
            'last_release'    => $release,
            'last_entry_uuid' => $uuid ?: null,
            'last_batch_id'   => $batchId,
            'sample'          => $sample,
            'updated_at'      => $now,
        ];

        $opened = $this->findOrOpen($fingerprint, $environment, $mutable + [
            'fingerprint'     => $fingerprint,
            'environment'     => $environment,
            'app'             => $app,
            'type'            => $type,
            'status'          => self::STATUS_UNRESOLVED,
            'exception_class' => $class,
            'occurrences'     => 1,
            'users_affected'  => 0,
            'first_seen_at'   => $occurredAt,
            'last_seen_at'    => $occurredAt,
            'first_release'   => $release,
            'created_at'      => $now,
        ]);
        if ($opened === null) {
            return false;
        }

        [$issue, $isNew] = $opened;
        $regressed = false;
        $counted   = $isNew;

        if (! $isNew) {
            if ($backfill?->alreadyCounted($issue, $occurredAt, fn () => $this->holdsEntry($issue, $uuid))) {
                return false;
            }

            $regressed = $issue->status === self::STATUS_RESOLVED && ! $backfill && $this->reopen($issue, $release, $occurredAt);

            // An exception storm: past a rate per minute the issue is only counted. The snapshot,
            // the occurrence row and the user bookkeeping are what cost queries, and the
            // hundredth identical event in a minute adds nothing to them. Alert rules still run:
            // a burst can cross a spike threshold and stop before another occurrence comes.
            if (! $backfill && ! $regressed && $this->overDetailRate((int) $issue->id)) {
                $this->countOccurrence($issue, $occurredAt, null);
                $counted = true;

                $this->bumpBucket((int) $issue->id, $occurredAt);

                if ($alert) {
                    $this->raiseAlerts($issue, false, false, $occurredAt);
                }

                return true;
            }

            $this->countOccurrence($issue, $occurredAt, $mutable);
            $counted = true;
        }

        $usersAfter = $this->countUser($issue, $userKey, $occurredAt);

        $this->bumpBucket((int) $issue->id, $occurredAt);

        $this->telescopeQuery('telescope_lens_issue_events')->insert([
            'issue_id'    => $issue->id,
            'entry_uuid'  => $uuid,
            'event_id'    => $eventId ?: null,
            'batch_id'    => $batchId,
            'user_key'    => $userKey,
            'release'     => $release,
            'culprit'     => $culprit,
            'message'     => mb_substr($message, 0, 500),
            'tags'        => $tags === [] ? null : json_encode($tags, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'level'       => $level,
            'handled'     => $handled,
            'occurred_at' => $occurredAt,
        ]);

        $this->countTags((int) $issue->id, $tags);

        if ($release !== null && ! $backfill) {
            $this->trackRelease($app, $environment, $release, $occurredAt);
        }

        // Trimming on every write would cost two queries per exception; one in ten keeps the table bounded.
        if (random_int(1, 10) === 1) {
            $this->trimEvents((int) $issue->id);
        }

        $woke = ! $isNew && ! $backfill && $this->wakeIfSnoozeEnded($issue, (int) $issue->occurrences + 1, $usersAfter, $occurredAt);

        if ($alert && ! $backfill) {
            $this->raiseAlerts($issue, $isNew, $regressed, $occurredAt, $tags, $woke);
            // A snooze ending is not a regression: the ticket only hears about real returns.
            $this->whenCommitted(fn () => app(\DevSarto\TelescopeLens\Services\Integrations\AutoTicketer::class)->consider($issue, $isNew, $regressed));
        }

        return true;
    }

    /**
     * The issue with this fingerprint, opened with `$columns` when there is none.
     *
     * @return array{0: object, 1: bool}|null  The issue as it was before this occurrence, and
     *                                          whether this call opened it. Null if it vanished.
     */
    private function findOrOpen(string $fingerprint, string $environment, array $columns): ?array
    {
        $find = fn (bool $latest = false) => $this->telescopeQuery('telescope_lens_issues')
            ->where('fingerprint', $fingerprint)->where('environment', $environment)
            ->when($latest, fn ($query) => $query->lockForUpdate())->first();

        // Look first: the common case is an issue that already exists, and an ignored
        // INSERT would still consume an auto-increment id on MySQL and SQLite.
        $issue = $find() ?? $this->mergedInto($fingerprint, $environment);
        if ($issue !== null) {
            return [$issue, false];
        }

        // INSERT … ON CONFLICT DO NOTHING on every driver: no exception to catch, so
        // an open Postgres transaction is never poisoned when two requests race here.
        $inserted = $this->telescopeQuery('telescope_lens_issues')->insertOrIgnore($columns);

        // A locking read: inside a transaction MySQL answers a plain one from the snapshot the first
        // look took, where an issue another process opened since does not exist, and this event
        // would be dropped.
        $issue = $find(latest: true);

        return $issue === null ? null : [$issue, $inserted === 1];
    }

    /** Reopens a resolved issue this occurrence counts against. True when this call reopened it. */
    private function reopen(object $issue, ?string $release, string $occurredAt): bool
    {
        if (! $this->reopens($issue, $release)) {
            return false;
        }

        // Conditional update: only one concurrent request can reopen the issue.
        $reopened = $this->telescopeQuery('telescope_lens_issues')
            ->where('id', $issue->id)->where('status', self::STATUS_RESOLVED)
            ->update([
                'status'                  => self::STATUS_UNRESOLVED,
                'regressed_at'            => $occurredAt,
                'regressions'             => DB::raw('regressions + 1'),
                'resolve_in_next_release' => false,
            ]) === 1;

        if ($reopened) {
            $this->regressedIn((int) $issue->id, $release);
            $this->activity((int) $issue->id, 'regressed', ['release' => $release], $occurredAt);
        }

        return $reopened;
    }

    /**
     * One more occurrence of an existing issue. The newest occurrence also refreshes `$mutable`
     * (message, sample…); null counts it alone, as during a storm.
     */
    private function countOccurrence(object $issue, string $occurredAt, ?array $mutable): void
    {
        $update = ['occurrences' => DB::raw('occurrences + 1')];

        if ($occurredAt >= $issue->last_seen_at) {
            $update += ($mutable ?? []) + ['last_seen_at' => $occurredAt];
        }
        if ($mutable !== null && $occurredAt < $issue->first_seen_at) {
            $update['first_seen_at'] = $occurredAt;
        }

        $this->telescopeQuery('telescope_lens_issues')->where('id', $issue->id)->update($update);
    }

    /** Records the user against the issue. Returns the issue's affected users after this occurrence. */
    private function countUser(object $issue, ?string $userKey, string $occurredAt): int
    {
        $users = (int) $issue->users_affected;
        if ($userKey === null) {
            return $users;
        }

        $firstForUser = $this->telescopeQuery('telescope_lens_issue_users')->insertOrIgnore([
            'issue_id'      => $issue->id,
            'user_key'      => $userKey,
            'first_seen_at' => $occurredAt,
        ]);
        if ($firstForUser === 1) {
            $this->telescopeQuery('telescope_lens_issues')->where('id', $issue->id)->increment('users_affected');
            $users++;
        }

        return $users;
    }

    private function trackRelease(string $app, string $environment, string $release, string $occurredAt): void
    {
        try {
            $this->bestEffort(fn () => app(ReleaseTracker::class)->seen($app, $environment, $release, $occurredAt));
        } catch (\Throwable) {
            // The release list is a convenience; the issue is recorded.
        }
    }

    /** The issue a merged fingerprint now belongs to. Only asked when no issue has the fingerprint itself. */
    private function mergedInto(string $fingerprint, string $environment): ?object
    {
        $issueId = $this->telescopeQuery('telescope_lens_merged_fingerprints')
            ->where('fingerprint', $fingerprint)->where('environment', $environment)->value('issue_id');

        return $issueId === null ? null : $this->telescopeQuery('telescope_lens_issues')->where('id', $issueId)->first();
    }

    /**
     * Does a new occurrence reopen this resolved issue? Always, unless it was resolved "in the
     * next release": then occurrences from the release it was resolved in are expected, and
     * only a different release shows the fix did not work.
     */
    private function reopens(object $issue, ?string $release): bool
    {
        if (empty($issue->resolve_in_next_release)) {
            return true;
        }

        return $release !== null && $release !== ($issue->resolved_in_release ?? null);
    }

    /**
     * An ignored issue with a condition ("until it happens 100 more times", "until 10 users
     * are affected", "until Monday") goes back to unresolved once the condition is met.
     */
    private function wakeIfSnoozeEnded(object $issue, int $occurrences, int $users, string $occurredAt): bool
    {
        if ($issue->status !== self::STATUS_IGNORED) {
            return false;
        }

        $until = $issue->snooze_until ?? null;
        $count = $issue->snooze_until_count ?? null;
        $seen  = $issue->snooze_until_users ?? null;

        $reason = match (true) {
            $until !== null && $occurredAt >= (string) $until => 'the snooze period ended',
            $count !== null && $occurrences >= (int) $count   => "it reached {$count} occurrences",
            $seen !== null && $users >= (int) $seen           => "it reached {$seen} affected users",
            default                                           => null,
        };

        if ($reason === null) {
            return false;
        }

        $woke = $this->telescopeQuery('telescope_lens_issues')
            ->where('id', $issue->id)->where('status', self::STATUS_IGNORED)
            ->update([
                'status'             => self::STATUS_UNRESOLVED,
                'snooze_until'       => null,
                'snooze_until_count' => null,
                'snooze_until_users' => null,
            ]) === 1;

        if ($woke) {
            $this->activity((int) $issue->id, 'unsnoozed', ['reason' => $reason], $occurredAt);
        }

        return $woke;
    }

    /**
     * The release the issue came back in, for the Releases page. Its own write, never fatal: the
     * column comes with a later migration than the issue's, and reopening must not wait for it.
     */
    private function regressedIn(int $issueId, ?string $release): void
    {
        try {
            $this->bestEffort(fn () => $this->telescopeQuery('telescope_lens_issues')
                ->where('id', $issueId)->update(['regressed_in_release' => $release]));
        } catch (\Throwable) {
            // Not migrated yet: the issue is reopened all the same.
        }
    }

    /** A line in the issue's history, written by the system. Never fatal. */
    private function activity(int $issueId, string $action, array $data, string $at): void
    {
        try {
            $this->bestEffort(fn () => $this->telescopeQuery('telescope_lens_issue_activity')->insert([
                'issue_id'   => $issueId,
                'actor'      => null,
                'action'     => $action,
                'data'       => json_encode(array_filter($data, fn ($v) => $v !== null)),
                'created_at' => $at,
            ]));
        } catch (\Throwable) {
            // History is a convenience; the issue itself is already updated.
        }
    }

    /** @return array<string, string> Keys and values bounded to what the columns hold. */
    private function tags(mixed $tags): array
    {
        $clean = [];

        foreach (is_array($tags) ? $tags : [] as $key => $value) {
            $key = mb_substr(preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $key) ?? '', 0, 50);

            if ($key !== '' && is_scalar($value) && (string) $value !== '') {
                $clean[$key] = mb_substr((string) $value, 0, 150);
            }

            if (count($clean) >= 30) {
                break;
            }
        }

        return $clean;
    }

    /** One statement for all of an event's tags: insert the pair, or add one to its count. */
    private function countTags(int $issueId, array $tags): void
    {
        if ($tags === []) {
            return;
        }

        $rows = [];
        foreach ($tags as $key => $value) {
            $rows[] = ['issue_id' => $issueId, 'tag_key' => $key, 'tag_value' => $value, 'times' => 1];
        }

        $query = $this->telescopeQuery('telescope_lens_issue_tags');
        // Qualified with the table: a bare `times + 1` is ambiguous on PostgreSQL.
        $times = $query->getGrammar()->wrap('telescope_lens_issue_tags.times');

        $query->upsert($rows, ['issue_id', 'tag_key', 'tag_value'], ['times' => DB::raw($times . ' + 1')]);
    }

    private function raiseAlerts(object $issue, bool $isNew, bool $regressed, string $occurredAt, array $tags = [], bool $woke = false): void
    {
        $this->whenCommitted(fn () => $this->alerts->evaluate($issue, $isNew, $regressed, $occurredAt, $tags, $woke));
    }

    /**
     * Estimate of the last 60 minutes from the hourly buckets: all of the current hour plus
     * the share of the previous hour that is still inside the window. A burst that straddles
     * the top of the hour is therefore not split into two harmless halves.
     */
    public function occurrencesInLastHour(int $issueId, ?string $at = null): int
    {
        $now      = Carbon::parse($at ?? now()->toDateTimeString());
        $current  = $now->copy()->startOfHour();
        $previous = $current->copy()->subHour();

        $counts = $this->telescopeQuery('telescope_lens_issue_stats')
            ->where('issue_id', $issueId)
            ->whereIn('bucket', [$current->toDateTimeString(), $previous->toDateTimeString()])
            ->pluck('count', 'bucket');

        $inCurrent  = 0;
        $inPrevious = 0;
        foreach ($counts as $bucket => $count) {
            if (substr((string) $bucket, 0, 13) === $current->format('Y-m-d H')) {
                $inCurrent = (int) $count;
            } else {
                $inPrevious = (int) $count;
            }
        }

        $stillInWindow = 1 - (($now->minute * 60 + $now->second) / 3600);

        return $inCurrent + (int) round($inPrevious * $stillInWindow);
    }

    /** Adds one occurrence to the issue's hourly trend bucket. */
    private function bumpBucket(int $issueId, string $occurredAt): void
    {
        $bucket = Carbon::parse($occurredAt)->startOfHour()->toDateTimeString();
        $stats  = $this->telescopeQuery('telescope_lens_issue_stats');

        if ($stats->insertOrIgnore(['issue_id' => $issueId, 'bucket' => $bucket, 'count' => 1]) !== 1) {
            $this->telescopeQuery('telescope_lens_issue_stats')
                ->where('issue_id', $issueId)->where('bucket', $bucket)->increment('count');
        }
    }

    /** True once this issue has had more detailed recordings this minute than configured. */
    private function overDetailRate(int $issueId): bool
    {
        $limit = (int) config('telescope-lens.issues.detail_per_minute', 60);
        if ($limit <= 0) {
            return false;
        }

        try {
            $key = 'telescope-lens:detail:' . $issueId . ':' . now()->format('YmdHi');
            \Illuminate\Support\Facades\Cache::add($key, 0, 120);

            return (int) \Illuminate\Support\Facades\Cache::increment($key) > $limit;
        } catch (\Throwable) {
            return false;   // a broken cache must not cost us the detail
        }
    }

    /** Does the issue already hold an occurrence of this Telescope entry? */
    private function holdsEntry(object $issue, string $uuid): bool
    {
        return $uuid !== '' && $this->telescopeQuery('telescope_lens_issue_events')
            ->where('issue_id', $issue->id)
            ->where('entry_uuid', $uuid)
            ->exists();
    }

    /**
     * Everything needed to triage the issue after Telescope has pruned the
     * original entry (or when there never was one).
     */
    private function buildSample(
        array $event, string $class, string $message, string $occurredAt,
        ?string $release, ?string $culprit, ?string $userKey, array $tags,
    ): array {
        $maxFrames = max(1, (int) config('telescope-lens.issues.trace_frames', 30));
        $frames    = array_values(array_filter((array) ($event['frames'] ?? []), 'is_array'));

        return [
            'class'        => $class,
            'message'      => $message,
            'type'         => $event['type'] ?? 'exception',
            'level'        => $event['level'] ?? 'error',
            'handled'      => isset($event['handled']) ? (bool) $event['handled'] : null,
            'frames'       => array_slice($frames, 0, $maxFrames),
            'frames_total' => count($frames),
            'line_preview' => is_array($event['line_preview'] ?? null) ? $event['line_preview'] : [],
            'chain'        => array_slice(array_values(array_filter((array) ($event['chain'] ?? []), 'is_array')), 0, 5),
            'context'      => $event['context'] ?? null,
            'culprit'      => $culprit,
            'request'      => is_array($event['request'] ?? null) ? $event['request'] : null,
            'hostname'     => $event['hostname'] ?? null,
            'user_id'      => $userKey,
            'tags'         => $tags,
            'breadcrumbs'  => array_slice(array_values(array_filter((array) ($event['breadcrumbs'] ?? []), 'is_array')), -50),
            'event_id'     => $event['id'] ?? null,
            'entry_uuid'   => (string) ($event['entry_uuid'] ?? ''),
            'batch_id'     => $event['batch_id'] ?? null,
            'app'          => (string) ($event['app'] ?? ''),
            'release'      => $release,
            'occurred_at'  => $occurredAt,
        ];
    }

    private function timestamp(mixed $value): string
    {
        try {
            return $value ? Carbon::parse($value)->toDateTimeString() : now()->toDateTimeString();
        } catch (\Throwable) {
            return now()->toDateTimeString();
        }
    }
}
