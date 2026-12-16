<?php

namespace DevSarto\TelescopeLens\Jobs;

use DevSarto\TelescopeLens\Support\LensLog;
use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delivers a notice that is not about a single issue (alert limit reached, an
 * application that stopped reporting, …) to every configured channel.
 *
 * Like SendIssueAlertJob it never throws: a failing channel is logged.
 */
class SendAlertNoticeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @param array{event: string, headline: string, text: string} $notice */
    public function __construct(public readonly array $notice, public readonly ?array $channels = null)
    {
        $this->onConnection(config('telescope-lens.alerts.queue.connection'))
             ->onQueue(config('telescope-lens.alerts.queue.name'));
    }

    public function handle(AlertSender $sender): void
    {
        try {
            $sender->notice($this->notice, $this->channels);
        } catch (\Throwable $e) {
            LensLog::warning('alert notice job failed', ['exception' => $e->getMessage()]);
        }
    }
}
