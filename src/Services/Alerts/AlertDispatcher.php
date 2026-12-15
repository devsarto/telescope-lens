<?php

namespace DevSarto\TelescopeLens\Services\Alerts;

use DevSarto\TelescopeLens\Events\IssueAlertRaised;
use DevSarto\TelescopeLens\Jobs\SendAlertNoticeJob;
use DevSarto\TelescopeLens\Jobs\SendIssueAlertJob;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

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

    /** @return list<string> Channels that have a destination configured. */
    public function channels(): array
    {
        $channels = [];

        if (array_filter((array) config('telescope-lens.alerts.mail.to', []))) {
            $channels[] = 'mail';
        }
        if (config('telescope-lens.alerts.slack.webhook_url')) {
            $channels[] = 'slack';
        }
        if (config('telescope-lens.alerts.webhook.url')) {
            $channels[] = 'webhook';
        }

        return $channels;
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
                Log::warning('telescope-lens: an IssueAlertRaised listener failed', [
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
            Log::warning('telescope-lens: could not raise issue alert', [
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
            Log::warning("telescope-lens: alert cap of {$max}/hour reached — further alerts this hour are suppressed.");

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
