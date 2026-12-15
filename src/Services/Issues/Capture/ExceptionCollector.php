<?php

namespace DevSarto\TelescopeLens\Services\Issues\Capture;

use Throwable;
use WeakMap;

/**
 * Remembers the exceptions the application reported, as live objects.
 *
 * Telescope stores an exception as class, message and a list of file:line
 * pairs. The live object knows more — the function of every frame, the chain of
 * previous exceptions, whether anything caught it — and it exists even when
 * Telescope stores nothing (recording off, entry filtered out).
 *
 * One exception can reach the recorder by two routes: Telescope's storage hook
 * and the end-of-request flush. Which runs first depends on the application, so
 * neither assumes: both ask `claim()`, and only the first one gets it.
 *
 * State is held in a WeakMap keyed by the exception itself. It needs no
 * clearing between jobs in a long-lived worker, and it survives exactly as long
 * as something (Telescope's queue of entries, typically) still holds the
 * exception — which is as long as the second route could still show up.
 */
class ExceptionCollector
{
    private const MAX_PENDING = 25;

    /** @var WeakMap<Throwable, array{handled: bool|null, recorded: bool, at: string}> */
    private WeakMap $known;

    /** @var WeakMap<Throwable, true> Marked before or after the application reported them. */
    private WeakMap $unhandled;

    /** @var list<Throwable> Reported and not yet recorded; holds them alive until the flush. */
    private array $pending = [];

    /** @var list<array{level: string, message: string, context: array, at: string}> */
    private array $logs = [];

    public function __construct()
    {
        $this->known     = new WeakMap();
        $this->unhandled = new WeakMap();
    }

    /** The application reported this exception. */
    public function capture(Throwable $e): void
    {
        if (isset($this->known[$e])) {
            return;
        }

        $this->known[$e] = ['handled' => null, 'recorded' => false, 'at' => now()->toDateTimeString()];

        if (count($this->pending) < self::MAX_PENDING) {
            $this->pending[] = $e;
        }
    }

    /** The framework rendered an error response for it, or the job failed on it: nothing caught it. */
    public function markUnhandled(Throwable $e): void
    {
        // The handler may have converted the exception (a missing model becomes a 404) and
        // kept the original as `previous`.
        // A queue worker announces the failure before it reports the exception, so the mark
        // is kept on its own and does not depend on the order.
        for ($depth = 0; $e !== null && $depth < 5; $e = $e->getPrevious(), $depth++) {
            $this->unhandled[$e] = true;
        }
    }

    /**
     * Takes the right to record this exception. False when it has been recorded already.
     * An exception the collector never saw can be claimed too — once.
     */
    public function claim(Throwable $e): bool
    {
        $state = $this->known[$e] ?? ['handled' => null, 'recorded' => false, 'at' => now()->toDateTimeString()];

        if ($state['recorded']) {
            return false;
        }

        $this->known[$e] = ['recorded' => true] + $state;

        return true;
    }

    /**
     * Was it handled? False when the framework had to deal with it, true when the application
     * reported it and carried on, null when that cannot be known (console commands).
     */
    public function handled(Throwable $e): ?bool
    {
        if (isset($this->unhandled[$e])) {
            return false;
        }

        // In a web request every unhandled exception is marked when it is rendered, so one
        // that was reported and not marked was caught by the application.
        return isset($this->known[$e]) && ! app()->runningInConsole() ? true : null;
    }

    public function capturedAt(Throwable $e): ?string
    {
        return $this->known[$e]['at'] ?? null;
    }

    public function captureLog(string $level, string $message, array $context): void
    {
        if (count($this->logs) < self::MAX_PENDING) {
            $this->logs[] = ['level' => $level, 'message' => $message, 'context' => $context, 'at' => now()->toDateTimeString()];
        }
    }

    /**
     * Exceptions nothing has recorded yet. The caller records them and calls `claim()` on each.
     *
     * @return list<Throwable>
     */
    public function takePending(): array
    {
        $pending       = $this->pending;
        $this->pending = [];

        return array_values(array_filter($pending, fn (Throwable $e) => ! ($this->known[$e]['recorded'] ?? false)));
    }

    /** @return list<array{level: string, message: string, context: array, at: string}> */
    public function takeLogs(): array
    {
        $logs       = $this->logs;
        $this->logs = [];

        return $logs;
    }

    public function hasPending(): bool
    {
        return $this->pending !== [] || $this->logs !== [];
    }
}
