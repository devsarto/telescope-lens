<?php

namespace DevSarto\TelescopeLens\Services\Timing;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Collection;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\EntryUpdate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * Measures how long artisan commands and queued jobs run, and writes it on their Telescope
 * entry as `duration` (ms), the field requests already carry. Telescope itself records no
 * duration for them, and its entry times are kept to the second, so without this a command
 * or job could only be timed to within a second.
 *
 * Commands: the entry is still queued when Telescope stores the batch, so a batch filter
 * fills it in. Jobs: the entry was stored when the job was dispatched, so the duration goes
 * in as an update, queued before Telescope stores the worker's batch (register() runs
 * before Telescope's boot() adds its storage listeners).
 */
final class EntryDurations
{
    /** @var array<string, list<float>> command name → start times of runs still going */
    private array $running = [];

    /** @var array<string, list<float>> command name → durations (ms), in the order they finished */
    private array $finished = [];

    /** @var array<string, float> job entry uuid → start time */
    private array $jobs = [];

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

        $events->listen(JobProcessing::class, function (JobProcessing $event) {
            if ($uuid = $this->jobEntry($event->job)) {
                $this->jobs[$uuid] = microtime(true);
            }
        });
        $events->listen([JobProcessed::class, JobFailed::class], function (JobProcessed|JobFailed $event) {
            $uuid = $this->jobEntry($event->job);
            if ($uuid === null || ! isset($this->jobs[$uuid])) {
                return;
            }
            Telescope::recordUpdate(EntryUpdate::make($uuid, EntryType::JOB, ['duration' => $this->msSince($this->jobs[$uuid])]));
            unset($this->jobs[$uuid]);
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

    private function jobEntry(object $job): ?string
    {
        $uuid = method_exists($job, 'payload') ? ($job->payload()['telescope_uuid'] ?? null) : null;

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    private function msSince(float $start): float
    {
        return round((microtime(true) - $start) * 1000, 2);
    }
}
