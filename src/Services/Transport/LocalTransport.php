<?php

namespace DevSarto\TelescopeLens\Services\Transport;

use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use Illuminate\Support\Facades\Log;

/** Records the event in this application's own database; spools it when the database is not there. */
class LocalTransport implements EventTransport
{
    public function __construct(private readonly Spool $spool) {}

    public function send(array $event): bool
    {
        try {
            $recorded = app(IssueRecorder::class)->recordEvent($event);
        } catch (\Throwable $e) {
            // Most likely the database itself is the problem. The event waits on disk.
            $event['_lens_local'] = true;
            return $this->spooling() && $this->spool->write($event);
        }

        // A working database right now is the moment to hand in what was waiting.
        if ($recorded && $this->spooling() && ! $this->spool->isEmpty()) {
            app(SpoolFlusher::class)->flush(20);
        }

        return $recorded;
    }

    public function replay(array $events): bool
    {
        try {
            foreach ($events as $event) {
                app(IssueRecorder::class)->recordEvent($event, dedupe: true);
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('telescope-lens: spooled events could not be recorded yet', ['exception' => $e->getMessage(), 'telescope_lens' => true]);

            return false;
        }
    }

    private function spooling(): bool
    {
        return (bool) config('telescope-lens.spool.enabled', true);
    }
}
