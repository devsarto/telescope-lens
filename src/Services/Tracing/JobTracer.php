<?php

namespace DevSarto\TelescopeLens\Services\Tracing;

use DateInterval;
use DateTimeInterface;
use DevSarto\TelescopeLens\Support\JobContent;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Queue;
use Illuminate\Support\Carbon;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\EntryUpdate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Throwable;

/**
 * Follows each attempt of a queued job and writes what Telescope does not record onto the
 * job's Telescope entry: how long it ran (`duration`, ms), which attempt it was (`attempt`),
 * and a record per attempt (JobContent) with its outcome, start, run time, the exception
 * class that ended it, the backoff it was released with, and how long it waited on the queue.
 *
 * Queue wait: when a job is queued while Telescope records, its payload gets the time, to the
 * microsecond, and the delay it was queued with (`telescope_lens`). The first attempt waited
 * from then plus the delay; a later attempt from the release before it plus its backoff
 * (worked out when read, as the two attempts may run on different workers).
 *
 * Where each attempt ran: before the worker's batch is stored, one of its entries gets the tag
 * `lens:job:<uuid>:<attempt>` (JobTag), so the batch leads back to its job and attempt, and a
 * job queued inside it leads back to the job that queued it.
 *
 * Each attempt is stored as its own batch, as Sentry closes each attempt's transaction.
 * Telescope stores a worker's batch when a job finishes or fails for good, but not when an
 * attempt is released to be tried again: what it recorded would be stored with whatever the
 * worker stores next, often another job's run. So a released attempt is stored here, once the
 * worker has reported its exception: at the worker's next loop, or when it stops. (A worker
 * run with --once ends there, and Telescope stores what is left when the process ends.)
 *
 * The listeners are added in the service provider's register(), before Telescope's boot()
 * adds the ones that store the worker's batch, so what is written here is stored with it.
 * None of them ever throws: monitoring must not break the job it watches.
 */
final class JobTracer
{
    public const PAYLOAD_KEY = 'telescope_lens';

    /** @var array<string, array{clock: float, started_at: string, attempt: int, wait_ms: float|null}> job entry uuid → its attempt running now */
    private array $running = [];

    /** @var array<string, string> job entry uuid → the exception class that ended its attempt */
    private array $thrown = [];

    /** @var array{0: string, 1: int}|null the released attempt whose batch is still to be stored: [job uuid, attempt] */
    private ?array $released = null;

    public function __construct(private readonly Container $container) {}

    public function register(Dispatcher $events): void
    {
        // Once per application, like Telescope's own hook. An application built again in the
        // same process (tests) adds another: they compute the same value under the same key.
        Queue::createPayloadUsing(static fn ($connection, $queue, array $payload) => self::stamp($payload));

        $events->listen(JobProcessing::class, fn (JobProcessing $event) => $this->quietly(fn () => $this->started($event)));
        $events->listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $event) => $this->quietly(fn () => $this->threw($event->job, $event->exception)));
        $events->listen(JobReleasedAfterException::class, fn (JobReleasedAfterException $event) => $this->quietly(fn () => $this->released($event->job, $this->backoff($event), $event->connectionName)));
        $events->listen([JobProcessed::class, JobFailed::class], fn (JobProcessed|JobFailed $event) => $this->quietly(fn () => $this->ended($event)));
        // Returning nothing: the worker pauses when a Looping listener returns false.
        $events->listen([Looping::class, WorkerStopping::class], function () {
            $this->quietly(fn () => $this->storeReleased());
        });
    }

    /**
     * What a job's payload carries for the queue wait: when it was queued and its delay.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, array<string, float|int>>
     */
    public static function stamp(array $payload): array
    {
        try {
            if (! Telescope::isRecording()) {
                return [];
            }
            $command = $payload['data']['command'] ?? null;
            $delay   = is_object($command) && isset($command->delay) ? self::seconds($command->delay) : null;

            return [self::PAYLOAD_KEY => array_filter([
                'queued_at' => (float) Carbon::now()->format('U.u'),
                'delay'     => $delay,
            ], fn ($value) => $value !== null)];
        } catch (Throwable) {
            return [];
        }
    }

    private function started(JobProcessing $event): void
    {
        if ($event->connectionName !== 'sync') {
            // Normally stored at the loop already; a worker that skipped it must not mix two attempts.
            $this->storeReleased();
            // A worker runs one queued job at a time: anything left ended without an event (a timeout).
            $this->running = [];
            $this->thrown  = [];
        }

        $uuid = $this->entryUuid($event->job);
        if ($uuid === null) {
            return;
        }

        $now     = Carbon::now();
        $attempt = max(1, (int) $this->ask(fn () => $event->job->attempts(), 1));

        $this->running[$uuid] = [
            'clock'      => microtime(true),
            'started_at' => $now->format('Y-m-d\TH:i:s.uP'),
            'attempt'    => $attempt,
            'wait_ms'    => $attempt === 1 ? $this->firstWait($event->job, $now) : null,
        ];
    }

    private function threw(Job $job, Throwable $exception): void
    {
        $uuid = $this->entryUuid($job);
        if ($uuid !== null && isset($this->running[$uuid])) {
            $this->thrown[$uuid] = $exception::class;
        }
    }

    /**
     * The attempt threw and goes back on the queue. Its record goes with its own batch, stored
     * once the worker has reported the exception (storeReleased()); the job's link to the run
     * that finished it is left alone (AttemptUpdate): this run is found by its tag.
     */
    private function released(Job $job, ?int $backoff, ?string $connection): void
    {
        $uuid = $this->entryUuid($job);
        $run  = $uuid !== null ? $this->running[$uuid] ?? null : null;
        if ($run === null) {
            return;
        }

        $change = JobContent::attemptChange($run['attempt'], $this->record($run, 'released', $this->thrown[$uuid] ?? null) + array_filter(['backoff_s' => $backoff], fn ($value) => $value !== null));
        unset($this->running[$uuid], $this->thrown[$uuid]);

        if ($change !== []) {
            Telescope::recordUpdate(AttemptUpdate::make($uuid, EntryType::JOB, $change));
        }
        if ($connection !== 'sync') {
            $this->released = [$uuid, $run['attempt']];
        }
    }

    /** Stores the released attempt's batch, and stops recording until the next job, as Telescope does after one. */
    private function storeReleased(): void
    {
        if ($this->released === null) {
            return;
        }
        [$uuid, $attempt] = $this->released;
        $this->released   = null;

        $this->tagWorkerBatch($uuid, $attempt);
        Telescope::store($this->container->make(EntriesRepository::class));
        Telescope::stopRecording();
    }

    /** The attempt finished (or released itself) or failed for good: Telescope stores the batch next. */
    private function ended(JobProcessed|JobFailed $event): void
    {
        $uuid = $this->entryUuid($event->job);
        $run  = $uuid !== null ? $this->running[$uuid] ?? null : null;
        if ($run === null) {
            return;
        }

        [$outcome, $exception] = $event instanceof JobFailed
            ? ['failed', $event->exception::class]
            : [$this->ask(fn () => $event->job->isReleased(), false) ? 'released' : 'processed', null];

        $record = $this->record($run, $outcome, $exception ?? $this->thrown[$uuid] ?? null);
        unset($this->running[$uuid], $this->thrown[$uuid]);

        Telescope::recordUpdate(EntryUpdate::make($uuid, EntryType::JOB, [
            'duration' => $record['duration_ms'],
            'attempt'  => $run['attempt'],
        ] + JobContent::attemptChange($run['attempt'], $record)));

        if ($event->connectionName !== 'sync') {
            $this->tagWorkerBatch($uuid, $run['attempt']);
        }
    }

    /** One entry of the batch about to be stored names the job and attempt; a sync job shares its caller's batch. */
    private function tagWorkerBatch(string $uuid, int $attempt): void
    {
        foreach (Telescope::$entriesQueue as $entry) {
            if ($entry instanceof IncomingEntry) {
                $entry->tags([JobTag::for($uuid, $attempt)]);

                return;
            }
        }
    }

    /** @param array{clock: float, started_at: string, attempt: int, wait_ms: float|null} $run */
    private function record(array $run, string $outcome, ?string $exception): array
    {
        return array_filter([
            'outcome'     => $outcome,
            'started_at'  => $run['started_at'],
            'duration_ms' => round((microtime(true) - $run['clock']) * 1000, 2),
            'wait_ms'     => $run['wait_ms'],
            'exception'   => $exception,
        ], fn ($value) => $value !== null);
    }

    /** From when the job was queued, less the delay it was queued with, to now. */
    private function firstWait(Job $job, Carbon $now): ?float
    {
        $payload  = $this->ask(fn () => $job->payload(), []);
        $stamp    = is_array($payload[self::PAYLOAD_KEY] ?? null) ? $payload[self::PAYLOAD_KEY] : [];
        $queuedAt = $stamp['queued_at'] ?? null;
        if (! is_numeric($queuedAt)) {
            return null;
        }
        // The queue's own record of the delay when it keeps one (Laravel 12), else the job's.
        $delay = is_numeric($payload['delay'] ?? null) ? (int) $payload['delay'] : (int) ($stamp['delay'] ?? 0);

        return max(0.0, round(((float) $now->format('U.u') - (float) $queuedAt - $delay) * 1000, 1));
    }

    private function entryUuid(Job $job): ?string
    {
        $uuid = $this->ask(fn () => $job->payload()['telescope_uuid'] ?? null, null);

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    /**
     * The backoff the attempt was released with. Laravel 12 puts it on the event; Laravel 11
     * does not, so it is worked out from the job's own backoff as the worker does. A worker's
     * --backoff option is not visible here: then it is not known.
     */
    private function backoff(JobReleasedAfterException $event): ?int
    {
        if (isset($event->backoff)) {
            return (int) $event->backoff;
        }

        $backoff = $this->ask(fn () => $event->job->backoff(), null);
        if ($backoff === null || $backoff === '') {
            return null;
        }
        $steps   = explode(',', (string) $backoff);
        $attempt = max(1, (int) $this->ask(fn () => $event->job->attempts(), 1));

        return (int) ($steps[$attempt - 1] ?? end($steps));
    }

    /** A job's delay in seconds, as the queue reads it; null for what it cannot read. */
    private static function seconds(mixed $delay): ?int
    {
        return match (true) {
            is_int($delay)                     => max(0, $delay),
            $delay instanceof DateTimeInterface => max(0, $delay->getTimestamp() - Carbon::now()->getTimestamp()),
            $delay instanceof DateInterval      => max(0, Carbon::now()->add($delay)->getTimestamp() - Carbon::now()->getTimestamp()),
            default                             => null,
        };
    }

    /** A value from the queue's job object, which a driver or a test double may not offer. */
    private function ask(\Closure $read, mixed $default): mixed
    {
        try {
            return $read();
        } catch (Throwable) {
            return $default;
        }
    }

    private function quietly(\Closure $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
            // Monitoring must never break the job it watches.
        }
    }
}
