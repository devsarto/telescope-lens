<?php

namespace DevSarto\TelescopeLens\Services\Transport;

/** Delivers spooled events through the transport, oldest first, and stops at the first failure. */
class SpoolFlusher
{
    private bool $running = false;

    public function __construct(private readonly Spool $spool) {}

    /** @return array{delivered: int, remaining: int, pruned: int} */
    public function flush(int $limit = 500, int $batch = 50, ?EventTransport $transport = null): array
    {
        $delivered = 0;

        // Recording a spooled event can itself notice a non-empty spool; one flush at a time.
        if ($this->running) {
            return ['delivered' => 0, 'remaining' => $this->spool->count(), 'pruned' => 0];
        }
        $this->running = true;

        try {
            $pruned    = $this->spool->prune();
            $transport ??= app(EventTransport::class);

            foreach (array_chunk($this->spool->files($limit), max(1, $batch)) as $files) {
                $events = [];
                foreach ($files as $file) {
                    $event = $this->spool->read($file);
                    if ($event === null) {
                        $this->spool->delete($file);   // unreadable: nothing to deliver
                        continue;
                    }
                    $events[$file] = $event;
                }

                if ($events === []) {
                    continue;
                }

                if (! $transport->replay(array_values($events))) {
                    break;
                }

                foreach (array_keys($events) as $file) {
                    $this->spool->delete($file);
                    $delivered++;
                }
            }
        } finally {
            $this->running = false;
        }

        return ['delivered' => $delivered, 'remaining' => $this->spool->count(), 'pruned' => $pruned];
    }
}
