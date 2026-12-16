<?php

namespace DevSarto\TelescopeLens\Jobs;

use DevSarto\TelescopeLens\Services\Transport\DeferredTransport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Laravel\Telescope\Telescope;

final class DeliverEventJob implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public function __construct(private readonly array $event)
    {
        $this->beforeCommit()->onConnection(DeferredTransport::connection())
            ->onQueue(config('telescope-lens.event_queue') ?: config('telescope-lens.queue.name'));
    }

    public function failed(?\Throwable $exception): void
    {
        app(DeferredTransport::class)->buffer($this->event);
    }

    public function handle(DeferredTransport $transport): void
    {
        try {
            if (Telescope::withoutRecording(fn () => $transport->deliver([$this->event]))) {
                return;
            }
        } catch (\Throwable) {
            // Storage outage. Replay from the spool instead of reporting an issue about Lens.
        }

        $transport->buffer($this->event);
    }
}
