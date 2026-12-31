<?php

namespace DevSarto\TelescopeLens\Services\Tracing;

use DateInterval;
use DateTimeInterface;
use DevSarto\TelescopeLens\Services\Performance\JobRollup;
use DevSarto\TelescopeLens\Span;
use DevSarto\TelescopeLens\Support\JobContent;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Queue;
use Illuminate\Queue\TimeoutExceededException;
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
 * Each attempt is stored as its own batch, as Sentry closes each attempt's transaction, with
 * the exception the worker reported for it. Telescope stores a worker's batch when a job
 * finishes, but not when an attempt is released (what it recorded would be stored with
 * whatever the worker stores next, often another job's run) nor once it times out (the worker
 * kills itself), and when a job fails for good it stores before the worker has reported the
 * exception, which is then not recorded. So those attempts are stored here, after the report:
 * at the worker's next loop, when it stops (a timeout stops it), or when the process ends (a
 * worker run with --once, as `queue:listen` runs each job, has no next loop). For a final
 * failure, Telescope's own store is held back by counting one more job in progress, which it
 * counts down on the failure.
 *
 * A retried job keeps its entry, and its attempts are numbered on from the ones it made:
 * `queue:retry` has RetryStamp renew its stamp with them, and Horizon's Retry, which leaves no
 * chance to, has them read from the entry when the job starts.
 *
 * The listeners are added in the service provider's register(), before Telescope's boot()
 * adds the ones that store the worker's batch, so what is written here is stored with it.
 * A sync job runs inside whatever dispatched it, and its entries are stored in that batch: it
 * gets no batch of its own. It gets a span instead (as Sentry nests it in the caller's trace):
 * the caller's timeline shows the job, with what it ran under it.
 *
 * None of them ever throws: monitoring must not break the job it watches.
 */
final class JobTracer
{
    public const PAYLOAD_KEY = 'telescope_lens';

    /** @var array<string, array{clock: float, started_at: string, attempt: int, wait_ms: float|null, name: string, queue: string, connection: string}> job entry uuid → its attempt running now */
    private array $running = [];

    /** @var array<string, Span> job entry uuid → the span around its sync run */
    private array $spans = [];

    /** @var array<string, string> job entry uuid → the exception class that ended its attempt */
    private array $thrown = [];

    /** @var array{0: string, 1: int}|null the attempt whose batch is still to be stored: [job uuid, attempt] */
    private ?array $pending = null;

    public function __construct(private readonly Container $container) {}

    public function register(Dispatcher $events): void
    {
        // Once per application, like Telescope's own hook. An application built again in the
        // same process (tests) adds another: they compute the same value under the same key.
        Queue::createPayloadUsing(static fn ($connection, $queue, array $payload) => self::stamp($payload));
        JobTag::register();

        $events->listen(JobProcessing::class, fn (JobProcessing $event) => $this->quietly(fn () => $this->started($event)));
        $events->listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $event) => $this->quietly(fn () => $this->threw($event->job, $event->exception)));
        $events->listen(JobReleasedAfterException::class, fn (JobReleasedAfterException $event) => $this->quietly(fn () => $this->released($event->job, $this->backoff($event), $event->connectionName)));
        $events->listen([JobProcessed::class, JobFailed::class], fn (JobProcessed|JobFailed $event) => $this->quietly(fn () => $this->ended($event)));
        $events->listen(JobTimedOut::class, fn (JobTimedOut $event) => $this->quietly(fn () => $this->timedOut($event->job, $event->connectionName)));
        $events->listen(JobRetryRequested::class, fn (JobRetryRequested $event) => $this->quietly(fn () => $this->container->make(RetryStamp::class)->apply($event)));
        // Returning nothing: the worker pauses when a Looping listener returns false.
        $events->listen([Looping::class, WorkerStopping::class], function () {
            $this->quietly(fn () => $this->storePending());
        });
        // A worker run with --once has no next loop: its process ends. Added here, in register(),
        // so it runs before the callback Telescope's boot() adds to store what is left.
        if ($this->container instanceof Application) {
            $this->container->terminating(fn () => $this->quietly(fn () => $this->storePending()));
        }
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
            $this->storePending();
            // A worker runs one queued job at a time: anything left ended without an event (a timeout).
            $this->running = [];
            $this->thrown  = [];
            $this->spans   = [];
        }

        $uuid = $this->entryUuid($event->job);
        if ($uuid === null) {
            return;
        }

        $now     = Carbon::now();
        $payload = (array) $this->ask(fn () => $event->job->payload(), []);
        $stamp   = is_array($payload[self::PAYLOAD_KEY] ?? null) ? $payload[self::PAYLOAD_KEY] : [];
        // The queue counts from 1 again after a retry; the stamp carries what came before.
        $try     = max(1, (int) $this->ask(fn () => $event->job->attempts(), 1));
        $attempt = $try + max(0, (int) ($stamp['attempts'] ?? 0));
        // Horizon's Retry pushes the payload again with no event to stamp it at, and marks it
        // `retry_of`: such a job is numbered on from its entry (one read, for these jobs only).
        if (isset($payload['retry_of'])) {
            $attempt = max($attempt, 1 + (int) $this->ask(fn () => $this->container->make(RetryStamp::class)->attemptsMade($uuid), 0));
        }

        $this->running[$uuid] = [
            'clock'      => microtime(true),
            'started_at' => $now->format('Y-m-d\TH:i:s.uP'),
            'attempt'    => $attempt,
            // A sync job runs in its caller, without waiting on a queue.
            'wait_ms'    => $try === 1 && $event->connectionName !== 'sync' ? $this->firstWait($payload, $stamp, $now) : null,
            'name'       => (string) $this->ask(fn () => $event->job->resolveName(), 'UnknownJob'),
            'queue'      => JobContent::queueName((string) $this->ask(fn () => $event->job->getQueue(), '')),
            'connection' => (string) $event->connectionName,
        ];

        if ($event->connectionName === 'sync') {
            $this->spans[$uuid] = Span::start($this->running[$uuid]['name'], ['job' => 'sync', 'job_uuid' => $uuid]);
        }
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
     * once the worker has reported the exception (storePending()); the job's link to the run
     * that finished it is left alone (AttemptUpdate): this run is found by its tag.
     */
    private function released(Job $job, ?int $backoff, ?string $connection): void
    {
        $uuid = $this->entryUuid($job);
        $run  = $uuid !== null ? $this->running[$uuid] ?? null : null;
        if ($run === null) {
            return;
        }

        $record = $this->record($run, 'released', $this->thrown[$uuid] ?? null);
        $change = JobContent::attemptChange($run['attempt'], $record + array_filter(['backoff_s' => $backoff], fn ($value) => $value !== null));
        unset($this->running[$uuid], $this->thrown[$uuid]);

        if ($change !== []) {
            Telescope::recordUpdate(AttemptUpdate::make($uuid, EntryType::JOB, $change));
        }
        if ($connection !== 'sync') {
            $this->pending = [$uuid, $run['attempt']];
        }
        $this->rollup($run, $record);
    }

    /**
     * The worker gave up on the attempt: it ran past its timeout. The worker kills itself next,
     * so its batch is stored when it stops. Had the timeout failed the job for good, the failure
     * has recorded the attempt already (ended()).
     */
    private function timedOut(Job $job, ?string $connection): void
    {
        $uuid = $this->entryUuid($job);
        $run  = $uuid !== null ? $this->running[$uuid] ?? null : null;
        if ($run === null) {
            return;
        }

        $record = $this->record($run, 'timed_out', TimeoutExceededException::class);
        $change = JobContent::attemptChange($run['attempt'], $record);
        unset($this->running[$uuid], $this->thrown[$uuid]);

        if ($change !== []) {
            Telescope::recordUpdate(AttemptUpdate::make($uuid, EntryType::JOB, $change));
        }
        if ($connection !== 'sync') {
            $this->pending = [$uuid, $run['attempt']];
        }
        $this->rollup($run, $record);
    }

    /** Stores the pending attempt's batch, and stops recording until the next job, as Telescope does after one. */
    private function storePending(): void
    {
        if ($this->pending === null) {
            return;
        }
        [$uuid, $attempt] = $this->pending;
        $this->pending    = null;

        $this->tagWorkerBatch($uuid, $attempt);
        Telescope::store($this->container->make(EntriesRepository::class));
        Telescope::stopRecording();
        self::telescopeJobsInProgress(fn () => []);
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

        if (isset($this->spans[$uuid])) {
            $this->spans[$uuid]->finish($event instanceof JobFailed ? $event->exception : null);
            unset($this->spans[$uuid]);
        }

        Telescope::recordUpdate(EntryUpdate::make($uuid, EntryType::JOB, [
            'duration' => $record['duration_ms'],
            'attempt'  => $run['attempt'],
        ] + JobContent::attemptChange($run['attempt'], $record)));

        if ($event->connectionName !== 'sync') {
            $this->tagWorkerBatch($uuid, $run['attempt']);

            if ($event instanceof JobFailed) {
                // The worker reports the exception after this: hold Telescope's store until then.
                self::telescopeJobsInProgress(fn (array $jobs) => [...$jobs, true]);
                $this->pending = [$uuid, $run['attempt']];
            }
        }
        $this->rollup($run, $record);
    }

    /**
     * The attempt, counted in its job's hourly numbers (the Jobs page). Last, and on its own:
     * a rollup that cannot be written must not undo what was recorded above.
     *
     * @param  array{name: string, queue: string, connection: string, wait_ms: float|null}  $run
     * @param  array{outcome: string, duration_ms: float}  $record
     */
    private function rollup(array $run, array $record): void
    {
        $this->quietly(fn () => $this->container->make(JobRollup::class)->record(
            $run['name'], $run['queue'], $run['connection'], $record['outcome'], $record['duration_ms'], $run['wait_ms'],
        ));
    }

    /**
     * Changes the jobs Telescope counts as in progress in this worker: it stores the worker's
     * batch when the count reaches none. Left alone if a Telescope version keeps no count.
     */
    private static function telescopeJobsInProgress(\Closure $change): void
    {
        \Closure::bind(static function () use ($change) {
            if (property_exists(Telescope::class, 'processingJobs') && is_array(static::$processingJobs)) {
                static::$processingJobs = $change(static::$processingJobs);
            }
        }, null, Telescope::class)();
    }

    /** One entry of the batch about to be stored names the job and attempt; a sync job shares its caller's batch. */
    private function tagWorkerBatch(string $uuid, int $attempt): void
    {
        foreach (Telescope::$entriesQueue as $entry) {
            if ($entry instanceof IncomingEntry) {
                $entry->tags(JobTag::forRun($uuid, $attempt));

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

    /**
     * From when the job was queued (or queued again by a retry), less the delay it was queued
     * with, to now.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $stamp
     */
    private function firstWait(array $payload, array $stamp, Carbon $now): ?float
    {
        // Horizon notes when it pushed a job; for its own Retry, that is when the job was queued again.
        $horizonRetry = isset($payload['retry_of']) && is_numeric($payload['pushedAt'] ?? null);
        $queuedAt     = $horizonRetry ? max((float) $payload['pushedAt'], (float) ($stamp['queued_at'] ?? 0)) : ($stamp['queued_at'] ?? null);
        if (! is_numeric($queuedAt)) {
            return null;
        }
        // A retry is pushed with no delay, whatever the first dispatch had. Else the queue's own
        // record of the delay when it keeps one (Laravel 12), or the job's.
        $delay = match (true) {
            $horizonRetry, isset($stamp['attempts']) => 0,
            is_numeric($payload['delay'] ?? null)    => (int) $payload['delay'],
            default                                  => (int) ($stamp['delay'] ?? 0),
        };

        return max(0.0, round(((float) $now->format('U.u') - (float) $queuedAt - $delay) * 1000, 1));
    }

    private function entryUuid(Job $job): ?string
    {
        $uuid = $this->ask(fn () => $job->payload()['telescope_uuid'] ?? null, null);

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    /**
     * The backoff the attempt was released with. Laravel 12 puts it on the event; Laravel 11
     * does not, so it is worked out as the worker does: from the job's own backoff, else from
     * the worker's --backoff, read from its command line. Not known when neither can be read.
     */
    private function backoff(JobReleasedAfterException $event): ?int
    {
        if (isset($event->backoff)) {
            return (int) $event->backoff;
        }

        $backoff = $this->ask(fn () => $event->job->backoff(), null);
        if ($backoff === null || $backoff === '') {
            $backoff = self::workerBackoff($_SERVER['argv'] ?? null);
        }
        if ($backoff === null || $backoff === '') {
            return null;
        }
        $steps   = explode(',', (string) $backoff);
        $attempt = max(1, (int) $this->ask(fn () => $event->job->attempts(), 1));

        return (int) ($steps[$attempt - 1] ?? end($steps));
    }

    /**
     * The --backoff a queue worker was started with ("0", its default, when not given); null
     * when the process is not a queue worker (Horizon's and queue:listen's workers included).
     */
    public static function workerBackoff(mixed $argv): ?string
    {
        if (! is_array($argv) || ! in_array($argv[1] ?? null, ['queue:work', 'horizon:work'], true)) {
            return null;
        }
        foreach ($argv as $i => $arg) {
            if (is_string($arg) && str_starts_with($arg, '--backoff=')) {
                return substr($arg, strlen('--backoff='));
            }
            if ($arg === '--backoff') {
                return is_string($argv[$i + 1] ?? null) ? $argv[$i + 1] : null;
            }
        }

        return '0';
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
