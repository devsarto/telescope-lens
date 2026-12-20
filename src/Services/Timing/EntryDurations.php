<?php

namespace DevSarto\TelescopeLens\Services\Timing;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * Measures how long artisan commands run, and writes it on their Telescope entry as
 * `duration` (ms), the field requests already carry. Telescope itself records no duration
 * for them, and its entry times are kept to the second, so without this a command could only
 * be timed to within a second. (Queued jobs are timed by JobTracer, with their attempts.)
 *
 * The entry is still queued when Telescope stores the batch, so a batch filter fills it in.
 */
final class EntryDurations
{
    /** @var array<string, list<float>> command name → start times of runs still going */
    private array $running = [];

    /** @var array<string, list<float>> command name → durations (ms), in the order they finished */
    private array $finished = [];

    private static ?\Closure $filter = null;

    public function register(Dispatcher $events): void
    {
        $events->listen(CommandStarting::class, function (CommandStarting $event) {
            if ($event->command !== null) {
                $this->running[$event->command][] = microtime(true);
            }
        });
        $events->listen(CommandFinished::class, function (CommandFinished $event) {
            $started = $event->command !== null && ! empty($this->running[$event->command])
                ? array_pop($this->running[$event->command])
                : null;
            if ($started !== null) {
                $this->finished[$event->command][] = $this->msSince($started);
            }
        });

        // First in line: Telescope stops at the first filter that returns false. A re-booted
        // application (tests, Octane) replaces the filter instead of stacking another.
        $filters = array_filter(Telescope::$filterBatchUsing, fn ($filter) => $filter !== self::$filter);
        self::$filter = fn (Collection $entries) => $this->timeCommands($entries);
        Telescope::$filterBatchUsing = [self::$filter, ...array_values($filters)];
    }

    /** Puts each finished command's duration on its queued entry; always keeps the batch. */
    public function timeCommands(Collection $entries): bool
    {
        foreach ($entries as $entry) {
            if (! $entry instanceof IncomingEntry || $entry->type !== EntryType::COMMAND || isset($entry->content['duration'])) {
                continue;
            }
            $name = $entry->content['command'] ?? null;
            if ($name !== null && ! empty($this->finished[$name])) {
                $entry->content['duration'] = array_shift($this->finished[$name]);
            }
        }

        // What is left belongs to commands Telescope ignored; a long-running worker must not keep it.
        $this->finished = [];

        return true;
    }

    private function msSince(float $start): float
    {
        return round((microtime(true) - $start) * 1000, 2);
    }
}
