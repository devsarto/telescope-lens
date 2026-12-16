<?php

namespace DevSarto\TelescopeLens\Jobs;

use DevSarto\TelescopeLens\Services\Integrations\TicketCreator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Opens a ticket for an issue, or comments on its ticket when the issue came back.
 * Runs on the alert queue and never throws, for the same reason the alert job does:
 * a failure here must not become an issue about the tracker.
 */
class CreateTicketJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const MAX_ATTEMPTS = 3;

    public function __construct(
        public readonly int $issueId,
        public readonly string $target,
        public readonly string $action = 'create',   // create | regression
        public readonly int $attempt = 1,
        public readonly ?int $regression = null,
    ) {
        $this->afterCommit();
        $this->onConnection(config('telescope-lens.alerts.queue.connection'))
             ->onQueue(config('telescope-lens.alerts.queue.name'));
    }

    public function handle(TicketCreator $tickets): void
    {
        try {
            if ($this->action === 'regression') {
                $tickets->commentRegression($this->issueId, $this->target, $this->regression ?? null);
            } else {
                $tickets->createIfMissing($this->issueId, $this->target, 'auto');
            }
        } catch (\Throwable $e) {
            // Jira having a bad minute must not mean this issue never gets its bug.
            if ($this->attempt < self::MAX_ATTEMPTS && $this->runsOnRealQueue()) {
                static::dispatch($this->issueId, $this->target, $this->action, $this->attempt + 1, $this->regression ?? null)
                    ->delay(now()->addMinutes(2 * $this->attempt));
            }
            logger()->warning('telescope-lens: automatic ticket failed', [
                'issue_id'  => $this->issueId,
                'target'    => $this->target,
                'action'    => $this->action,
                'exception' => $e->getMessage(),
                'attempt'   => $this->attempt,
                'telescope_lens' => true,
            ]);
        }
    }

    private function runsOnRealQueue(): bool
    {
        return $this->job !== null && $this->job->getConnectionName() !== 'sync';
    }
}
