<?php

namespace DevSarto\TelescopeLens\Services\Transport;

/** Delivers spooled events through the transport, oldest first, and stops at the first failure. */
class SpoolFlusher
{
    private bool $running = false;

    public function __construct(private readonly Spool $spool) {}

    /** @return array{delivered: int, remaining: int, pruned: int, set_aside: int} */
    public function flush(int $limit = 500, int $batch = 50, ?EventTransport $transport = null): array
    {
        $delivered = 0;
        $setAside  = 0;
        $pruned    = 0;

        // Recording a spooled event can itself notice a non-empty spool; one flush at a time.
        if ($this->running) {
            return ['delivered' => 0, 'remaining' => $this->spool->count(), 'pruned' => 0, 'set_aside' => 0];
        }
        $this->running = true;

        try {
            $pruned    = $this->spool->prune() + $this->spool->held()->prune();
            $transport ??= app(EventTransport::class);

            foreach (array_chunk($this->spool->files($limit), max(1, $batch)) as $files) {
                $events = [];
                foreach ($files as $file) {
                    $event = $this->spool->read($file);
                    if ($event === null) {
                        $this->spool->delete($file);   // unreadable: nothing to deliver
                        continue;
                    }
                    // Never deliverable here: out of the way, so it cannot block the events behind it.
                    if ($transport instanceof RefusesEvents && $transport->refuses($event)) {
                        $setAside += $this->spool->setAside($file) ? 1 : 0;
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

        return ['delivered' => $delivered, 'remaining' => $this->spool->count(), 'pruned' => $pruned, 'set_aside' => $setAside];
    }
}
