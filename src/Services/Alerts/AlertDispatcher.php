<?php

namespace DevSarto\TelescopeLens\Services\Alerts;

use DevSarto\TelescopeLens\Support\LensLog;
use DevSarto\TelescopeLens\Events\IssueAlertRaised;
use DevSarto\TelescopeLens\Jobs\SendAlertNoticeJob;
use DevSarto\TelescopeLens\Jobs\SendIssueAlertJob;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\Cache;

/**
 * Decides whether an issue event deserves an alert and hands it to the queue.
 *
 * Runs inside the recording hot path, so it only touches the database and the
 * cache. Delivery (SMTP, Slack, webhooks) happens in SendIssueAlertJob.
 *
 * Two brakes keep a bad deploy from flooding a channel:
 *   - a per-issue cooldown, claimed with a conditional UPDATE so concurrent
 *     requests cannot both win it;
 *   - a global cap on alerts per hour.
 */
class AlertDispatcher
{
    use UsesTelescopeDatabase;

    public const REASON_NEW        = 'new';
    public const REASON_REGRESSION = 'regression';
    public const REASON_SPIKE      = 'spike';
    public const REASON_TEST       = 'test';

    /** Is this kind of alert switched on at all? */
    public function wants(string $reason): bool
    {
        return (bool) config('telescope-lens.alerts.enabled', true)
            && (bool) config("telescope-lens.alerts.on.{$reason}", true);
    }

    /** @return list<string> Names of the channels that have a destination configured. */
    public function channels(): array
    {
        return app(AlertChannels::class)->names();
    }

    /**
     * An occurrence was recorded: decide which alerts it triggers. Never throws.
     *
     * @param  object  $issue  The issue row as it was before this occurrence.
     * @param  array   $tags   Tags of the occurrence, for rules that filter on them.
     */
    public function evaluate(object $issue, bool $isNew, bool $regressed, string $occurredAt, array $tags = [], bool $woke = false): void
    {
        try {
            $rules = app(AlertRules::class);

            if (! $rules->configured()) {
                $this->evaluateDefaults($issue, $isNew, $regressed || $woke, $occurredAt);

                return;
            }

            if (! config('telescope-lens.alerts.enabled', true)) {
                return;
            }

            $id     = (int) $issue->id;
            $status = $isNew || $regressed || $woke ? 'unresolved' : (string) $issue->status;
            $fresh  = null;
            $row    = function () use ($id, &$fresh) {
                return $fresh ??= $this->telescopeQuery('telescope_lens_issues')->where('id', $id)->first();
            };
            // Asked once however many spike rules there are.
            $lastHour = null;
            $inLastHour = function () use ($id, $occurredAt, &$lastHour) {
                return $lastHour ??= app(IssueRecorder::class)->occurrencesInLastHour($id, $occurredAt);
            };

            foreach ($rules->all() as $rule) {
                $fires = match ($rule['when']) {
                    'new'        => $isNew,
                    'regression' => $regressed || $woke,
                    // Ignored and resolved issues keep counting but stay silent.
                    'spike'      => $status === 'unresolved' && $inLastHour() >= $rule['threshold'],
                    'users'      => $status === 'unresolved' && (int) ($row()?->users_affected ?? 0) >= $rule['threshold'],
                    default      => false,   // unresolved_for and app_silent come from the scheduler
                };

                if ($fires && ($current = $row()) !== null && $rules->matches($rule, $current, $tags)) {
                    // Snoozes can notify people, but must never trigger a regression ticket.
                    if ($woke && $rule['when'] === self::REASON_REGRESSION && $rule['channels'] !== null) {
                        $channels = app(AlertChannels::class)->all();
                        $rule['channels'] = array_values(array_filter($rule['channels'], fn ($name) =>
                            ! in_array($channels[$name]['type'] ?? null, AlertChannels::TICKET_TYPES, true)
                        ));
                        if ($rule['channels'] === []) {
                            continue;
                        }
                    }
                    $regression = $regressed && $rule['when'] === self::REASON_REGRESSION && ! empty($issue->external_url)
                        ? (int) $issue->regressions + 1 : null;
                    $this->fire($id, $rule['when'], $rule, regression: $regression);
                }
            }
        } catch (\Throwable $e) {
            LensLog::warning('could not evaluate alert rules', ['issue_id' => $issue->id ?? null, 'exception' => $e->getMessage()]);
        }
    }

    /**
     * Rules evaluated on a schedule: issues left unresolved too long (escalation).
     *
     * @return int  Alerts queued.
     */
    public function evaluateScheduled(): int
    {
        if (! config('telescope-lens.alerts.enabled', true)) {
            return 0;
        }

        $rules = app(AlertRules::class);
        $sent  = 0;

        foreach ($rules->when('unresolved_for') as $rule) {
            $cutoff = now()->subHours($rule['hours'])->toDateTimeString();

            $issues = $this->telescopeQuery('telescope_lens_issues')
                ->where('status', 'unresolved')
                ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('regressed_at')->where('first_seen_at', '<=', $cutoff))
                    ->orWhere('regressed_at', '<=', $cutoff))
                ->orderBy('id')->limit(500)->get();

            foreach ($issues as $issue) {
                if ($rules->matches($rule, $issue)) {
                    // Once per open spell: a later reopening starts a new one.
                    $sent += $this->fire((int) $issue->id, 'unresolved_for', $rule, (string) ($issue->regressed_at ?? $issue->first_seen_at)) ? 1 : 0;
                }
            }
        }

        return $sent;
    }

    /** One rule fired for one issue: claim its cooldown, then queue the alert. */
    private function fire(int $issueId, string $reason, array $rule, ?string $spellStart = null, ?int $regression = null): bool
    {
        if (! $this->claimRule($issueId, $rule, $spellStart)) {
            return false;
        }

        try {
            event(new IssueAlertRaised($issueId, $reason));
        } catch (\Throwable $e) {
            LensLog::warning('an IssueAlertRaised listener failed', ['issue_id' => $issueId, 'exception' => $e->getMessage()]);
        }

        $channels = $rule['channels'] ?? null;
        $targets  = $channels === null ? $this->channels() : array_values(array_intersect($this->channels(), $channels));

        if ($targets === [] || ! $this->withinGlobalCap()) {
            return false;
        }

        SendIssueAlertJob::dispatch($issueId, $reason, $channels, 1, $rule['name'], $regression);

        return true;
    }

    private function claimRule(int $issueId, array $rule, ?string $spellStart): bool
    {
        $now = now()->toDateTimeString();
        $key = ['issue_id' => $issueId, 'rule' => $rule['name']];

        if ($this->telescopeQuery('telescope_lens_alert_log')->insertOrIgnore($key + ['last_sent_at' => $now]) === 1) {
            return true;
        }

        $cutoff = match ($rule['when']) {
            'new', 'users'   => null,                 // once per issue
            'unresolved_for' => $spellStart,          // once per open spell
            default          => now()->subMinutes($rule['throttle_minutes'])->toDateTimeString(),
        };

        if ($cutoff === null) {
            return false;
        }

        // Conditional update: of two requests racing here, one wins.
        return $this->telescopeQuery('telescope_lens_alert_log')->where($key)
            ->where('last_sent_at', $rule['when'] === 'unresolved_for' ? '<' : '<=', $cutoff)
            ->update(['last_sent_at' => $now]) === 1;
    }

    /** Without rules: new issues, regressions and spikes, to every channel. */
    private function evaluateDefaults(object $issue, bool $isNew, bool $regressed, string $occurredAt): void
    {
        // Slow requests and N+1 queries are worth seeing, not worth waking anyone for by default.
        // A rule with 'type' => 'performance' sends them.
        if (($issue->type ?? null) === 'performance') {
            return;
        }

        if ($isNew) {
            $this->raise((int) $issue->id, self::REASON_NEW);

            return;
        }

        if ($regressed) {
            $this->raise((int) $issue->id, self::REASON_REGRESSION);

            return;
        }

        if ($issue->status !== 'unresolved') {
            return; // ignored issues keep counting but stay silent
        }

        $threshold = (int) config('telescope-lens.alerts.spike.threshold', 50);
        if ($threshold > 0 && $this->wants(self::REASON_SPIKE)
            && app(IssueRecorder::class)->occurrencesInLastHour((int) $issue->id, $occurredAt) >= $threshold) {
            $this->raise((int) $issue->id, self::REASON_SPIKE);
        }
    }

    /** Returns true when an alert job was queued. Never throws. */
    public function raise(int $issueId, string $reason): bool
    {
        try {
            if (! $this->wants($reason) || ! $this->claimCooldown($issueId, $reason)) {
                return false;
            }

            // Host applications can listen for this to plug in their own channel. A listener
            // that throws must not take the built-in channels down with it.
            try {
                event(new IssueAlertRaised($issueId, $reason));
            } catch (\Throwable $e) {
                LensLog::warning('an IssueAlertRaised listener failed', [
                    'issue_id'  => $issueId,
                    'exception' => $e->getMessage(),
                ]);
            }

            if ($this->channels() === [] || ! $this->withinGlobalCap()) {
                return false;
            }

            SendIssueAlertJob::dispatch($issueId, $reason);

            return true;
        } catch (\Throwable $e) {
            LensLog::warning('could not raise issue alert', [
                'issue_id'  => $issueId,
                'reason'    => $reason,
                'exception' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Atomically marks the issue as "alerted just now".
     *
     * new        → only if it has never alerted (exactly once per issue)
     * regression → always (the resolved → unresolved flip already happens once)
     * spike      → only if the cooldown window has passed
     */
    private function claimCooldown(int $issueId, string $reason): bool
    {
        $query = $this->telescopeQuery('telescope_lens_issues')->where('id', $issueId);

        if ($reason === self::REASON_NEW) {
            $query->whereNull('last_alerted_at');
        } elseif ($reason === self::REASON_SPIKE) {
            $minutes = max(0, (int) config('telescope-lens.alerts.throttle_minutes', 30));
            $cutoff  = now()->subMinutes($minutes)->toDateTimeString();
            $query->where(fn ($q) => $q->whereNull('last_alerted_at')->orWhere('last_alerted_at', '<=', $cutoff));
        }

        $claimed = $query->update(['last_alerted_at' => now()->toDateTimeString()]) === 1;

        // MySQL reports changed rows, not matched rows: an alert in the same second as the
        // previous one writes an identical timestamp and counts as 0. A regression has no
        // cooldown to win (the recorder's conditional status flip already made it once-only),
        // so it must not depend on the row count.
        return $claimed || $reason === self::REASON_REGRESSION;
    }

    private function withinGlobalCap(): bool
    {
        $max = (int) config('telescope-lens.alerts.max_per_hour', 30);
        if ($max <= 0) {
            return true;
        }

        $key = 'telescope-lens:alerts:' . now()->format('YmdH');
        Cache::add($key, 0, 3700);
        $sent = (int) Cache::increment($key);

        if ($sent === $max + 1) {
            LensLog::warning("alert cap of {$max}/hour reached — further alerts this hour are suppressed.");

            // Say so once on the channels themselves: silence after a burst of alerts would
            // otherwise read as "it stopped", when new issues are still arriving.
            SendAlertNoticeJob::dispatch([
                'event'    => 'alerts.capped',
                'headline' => "Alert limit reached ({$max} per hour)",
                'text'     => 'More issues are being recorded, but no further alerts will be sent until '
                    . now()->addHour()->startOfHour()->format('H:i') . '. Open the issue list to see everything that is new.',
            ]);
        }

        return $sent <= $max;
    }
}
