<?php

namespace DevSarto\TelescopeLens\Services\Issues\Capture;

use DevSarto\TelescopeLens\Services\Transport\EventTransport;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns what happened into events and hands them to the transport.
 *
 * Three ways in:
 *   • `captureBatch()`  — Telescope stored a batch (the afterStoring hook);
 *   • `flush()`         — the request / job ended: exceptions Telescope did not
 *                         deliver, and error-level log lines;
 *   • `captureException()` / `captureMessage()` — the application called the
 *                         TelescopeLens API directly.
 *
 * Runs on the application's hot path, after the response where it can. It
 * never throws.
 */
class Capturer
{
    public function __construct(
        private readonly EventBuilder       $builder,
        private readonly EventFilter        $filter,
        private readonly ExceptionCollector $collector,
        private readonly Scope              $scope,
    ) {}

    /**
     * Events for the exceptions in one Telescope batch: built, filtered and scrubbed.
     *
     * @param  array<int, object>            $entries     Normalised entries of the batch.
     * @param  array<string, Throwable>      $exceptions  Live exceptions by entry uuid, when the hook has them.
     * @param  bool                          $replay      History from Telescope's tables (backfill).
     * @return list<array>
     */
    public function eventsFromBatch(array $entries, array $exceptions = [], bool $replay = false): array
    {
        $found = array_filter($entries, fn ($e) => is_object($e) && ($e->type ?? null) === 'exception');
        if ($found === []) {
            return [];
        }

        $context = $this->builder->batchContext($entries);
        $events  = [];

        foreach ($found as $entry) {
            try {
                $live = $exceptions[(string) ($entry->uuid ?? '')] ?? null;

                // Already recorded by the end-of-request flush: this is the same exception arriving again.
                if ($live !== null && ! $this->collector->claim($live)) {
                    continue;
                }

                $event = $this->builder->fromTelescopeEntry(
                    $entry, $context, $live, $live ? $this->collector->handled($live) : null, $replay,
                );

                if ($event !== null && ($event = $this->prepare($event)) !== null) {
                    $events[] = $event;
                }
            } catch (Throwable $e) {
                $this->warn('failed to build an event from a Telescope entry', $e);
            }
        }

        return $events;
    }

    /** The afterStoring hook. Returns the number of events handed to the transport. */
    public function captureBatch(array $entries, array $exceptions = []): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $sent = 0;
        foreach ($this->eventsFromBatch($entries, $exceptions) as $event) {
            $sent += $this->send($event) ? 1 : 0;
        }

        return $sent;
    }

    /** `TelescopeLens::captureException()`, and the flush. */
    public function captureException(Throwable $e, ?bool $handled = null): bool
    {
        if (! $this->enabled() || ! $this->collector->claim($e)) {
            return false;
        }

        try {
            $event = $this->prepare($this->builder->fromThrowable(
                $e, $handled ?? $this->collector->handled($e), $this->collector->capturedAt($e),
            ));

            return $event !== null && $this->send($event);
        } catch (Throwable $failure) {
            $this->warn('failed to capture an exception', $failure);

            return false;
        }
    }

    /** `TelescopeLens::captureMessage()`, and error-level log lines. */
    public function captureMessage(string $message, string $level = 'error', array $context = [], ?string $at = null): bool
    {
        if (! $this->enabled() || trim($message) === '') {
            return false;
        }

        try {
            $event = $this->prepare($this->builder->fromLog($level, $message, $context, $at));

            return $event !== null && $this->send($event);
        } catch (Throwable $failure) {
            $this->warn('failed to capture a message', $failure);

            return false;
        }
    }

    /**
     * End of a request, job or command: record what Telescope never delivered, then start
     * clean for the next one (queue workers and Octane keep this object alive).
     */
    public function flush(): int
    {
        $sent = 0;

        try {
            if ($this->enabled() && $this->collector->hasPending()) {
                foreach ($this->collector->takePending() as $exception) {
                    $sent += $this->captureException($exception) ? 1 : 0;
                }

                foreach ($this->collector->takeLogs() as $log) {
                    $sent += $this->captureMessage($log['message'], $log['level'], $log['context'], $log['at']) ? 1 : 0;
                }
            }
        } catch (Throwable $e) {
            $this->warn('flush failed', $e);
        }

        $this->scope->reset();

        return $sent;
    }

    /** An event built elsewhere (performance issues): filtered, scrubbed and sent like any other. */
    public function captureEvent(array $event): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        try {
            $event = $this->prepare($event);

            return $event !== null && $this->send($event);
        } catch (Throwable $e) {
            $this->warn('failed to capture an event', $e);

            return false;
        }
    }

    /** Filter, then scrub. Null when the application said to ignore the event. */
    public function prepare(array $event): ?array
    {
        return $this->filter->accepts($event) ? $this->filter->scrub($event) : null;
    }

    private function send(array $event): bool
    {
        try {
            return app(EventTransport::class)->send($event);
        } catch (Throwable $e) {
            $this->warn('failed to record an event', $e);

            return false;
        }
    }

    private function enabled(): bool
    {
        return (bool) config('telescope-lens.issues.enabled', true);
    }

    private function warn(string $what, Throwable $e): void
    {
        try {
            // `telescope_lens` marks the line as ours, so it is never captured as an issue itself.
            Log::warning('telescope-lens: ' . $what, ['exception' => $e->getMessage(), 'class' => get_class($e), 'telescope_lens' => true]);
        } catch (Throwable) {
            // Logging is broken too; there is nowhere left to say so.
        }
    }
}
