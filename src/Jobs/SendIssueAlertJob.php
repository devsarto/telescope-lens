<?php

namespace DevSarto\TelescopeLens\Jobs;

use DevSarto\TelescopeLens\Support\LensLog;
use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delivers one issue alert to every configured channel.
 *
 * This job never throws. Throwing would report an exception, Telescope would
 * record it, and the alert pipeline would start alerting about itself. A
 * failing channel is logged instead and, on a real queue, only that channel is
 * retried (so a flaky SMTP server does not repeat the Slack message).
 */
class SendIssueAlertJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, UsesTelescopeDatabase;

    public const MAX_ATTEMPTS = 3;

    /**
     * @param  list<string>|null  $channels  Null means every configured channel.
     */
    public function __construct(
        public readonly int    $issueId,
        public readonly string $reason,
        public readonly ?array $channels = null,
        public readonly int    $attempt = 1,
        public readonly ?string $rule = null,
        public readonly ?int $regression = null,
    ) {
        $this->afterCommit();
        $this->onConnection(config('telescope-lens.alerts.queue.connection'))
             ->onQueue(config('telescope-lens.alerts.queue.name'));
    }

    public function handle(AlertSender $sender): void
    {
        try {
            $issue = $this->telescopeQuery('telescope_lens_issues')->where('id', $this->issueId)->first();
            if ($issue === null) {
                return;
            }

            $results = $sender->send($issue, $this->reason, $this->channels, $this->rule !== null ? ['rule' => $this->rule] : [], $this->regression ?? null);
            $failed  = array_keys(array_filter($results, fn ($result) => $result !== true));

            if ($failed !== [] && $this->attempt < self::MAX_ATTEMPTS && $this->runsOnRealQueue()) {
                static::dispatch($this->issueId, $this->reason, $failed, $this->attempt + 1, $this->rule, $this->regression ?? null)
                    ->delay(now()->addSeconds(30 * $this->attempt));
            }
        } catch (\Throwable $e) {
            LensLog::warning('issue alert job failed', [
                'issue_id'  => $this->issueId,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /** Retrying inline on the sync driver would only stall the request that hit the error. */
    private function runsOnRealQueue(): bool
    {
        return $this->job !== null && $this->job->getConnectionName() !== 'sync';
    }
}
