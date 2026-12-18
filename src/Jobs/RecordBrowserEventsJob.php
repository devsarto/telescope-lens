<?php

namespace DevSarto\TelescopeLens\Jobs;

use DevSarto\TelescopeLens\Services\Browser\RequestLink;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\Transport\DeferredTransport;
use DevSarto\TelescopeLens\Support\LensLog;
use Illuminate\Bus\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Laravel\Telescope\Telescope;

/**
 * Records browser errors after the 202. The events were checked and scrubbed before they
 * were queued; here each is linked to its backend request and counted. Event ids make a
 * retry safe: one that was recorded is not counted twice.
 */
final class RecordBrowserEventsJob implements ShouldQueue, ShouldBeEncrypted
{
    use InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** How many times an unfound request is waited for before the error is recorded without its link. */
    private const LINK_WAITS = 2;

    /** @param list<array> $events  Normalised by BrowserEventNormalizer. */
    public function __construct(private readonly array $events, private readonly bool $alerts)
    {
        $this->onConnection(DeferredTransport::connection())
            ->onQueue(config('telescope-lens.event_queue') ?: config('telescope-lens.queue.name'));
    }

    public function backoff(): int
    {
        return 10;
    }

    public function handle(IssueRecorder $recorder, RequestLink $links): void
    {
        Telescope::withoutRecording(function () use ($recorder, $links) {
            $unlinked = false;
            $events   = [];

            foreach ($this->events as $event) {
                $id = $event['_request_id'] ?? null;
                unset($event['_request_id']);

                if (is_string($id) && ($link = $links->find($id)) !== null) {
                    $event = $link + $event;
                } elseif (is_string($id)) {
                    $unlinked = true;
                }
                $events[] = $event;
            }

            // The browser can report before Telescope has stored the page's request.
            if ($unlinked && $this->job !== null && $this->attempts() <= self::LINK_WAITS) {
                $this->release($this->backoff());

                return;
            }

            foreach ($events as $event) {
                try {
                    $recorder->recordEvent($event, alert: $this->alerts, dedupe: true);
                } catch (\Throwable $e) {
                    LensLog::warning('browser event could not be recorded', ['exception' => $e->getMessage()]);

                    throw $e;
                }
            }
        });
    }
}
