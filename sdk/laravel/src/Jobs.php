<?php

namespace Lens\Laravel;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\Worker;
use Illuminate\Support\Str;
use Throwable;
use WeakMap;

/** Follows queued jobs: one message for each attempt. A job that runs at once runs inside what dispatched it. */
final class Jobs
{
    /** In the payload of a job, beside Laravel's own fields: the trace of what dispatched it. */
    private const TRACE = 'lens_trace';

    /** And when it was dispatched and with what delay, both in seconds. */
    private const QUEUED = 'lens_queued_at';
    private const DELAY  = 'lens_delay';

    /** @var WeakMap<Job, Work> */
    private WeakMap $running;

    /** @var WeakMap<Job, Throwable> why the queue gave it up */
    private WeakMap $reasons;

    /** @param list<string> $ignore */
    public function __construct(private readonly Recorder $recorder, private readonly array $ignore)
    {
        $this->running = new WeakMap;
        $this->reasons = new WeakMap;
    }

    /** @return array<string, string|float> what is added to the payload of a new job. All its attempts share it */
    public function stamp(array $payload = [], string $connection = '', string $queue = ''): array
    {
        // One that runs at once tells of itself when it ends.
        if (isset($payload['displayName']) && config("queue.connections.{$connection}.driver") !== 'sync' && ! Str::is($this->ignore, $payload['displayName'])) {
            $this->recorder->innermost()?->frequent('job', $payload['displayName'] . ', queued' . ($queue === '' ? '' : ' on ' . basename($queue)),
                more: $this->recorder->more->has('jobs') && is_object($payload['data']['command'] ?? null) ? ['data' => More::properties($payload['data']['command'])] : []);
        }
        $delay = $payload['data']['command']->delay ?? null;
        $delay = match (true) {
            $delay instanceof DateTimeInterface => max(0, $delay->getTimestamp() - time()),
            $delay instanceof DateInterval      => max(0, (new DateTimeImmutable)->add($delay)->getTimestamp() - time()),
            default                             => is_numeric($delay) ? (float) $delay : 0,
        };

        return [self::TRACE => $this->recorder->trace(), self::QUEUED => microtime(true), self::DELAY => $delay];
    }

    public function start(JobProcessing $event): void
    {
        $job  = $event->job;
        $name = self::nameOf($job);
        if (Str::is($this->ignore, $name)) {
            return;
        }
        $this->running[$job] = $work = $this->recorder->begin(['kind' => 'job', 'name' => $name, 'trace' => $job->payload()[self::TRACE] ?? null, 'facts' => [
            'queue'      => basename((string) $job->getQueue()),   // of Amazon's queues the name is an address
            'connection' => $event->connectionName,
            'attempt'    => $job->attempts(),
            'max_tries'  => $job->maxTries(),   // null when only the worker knows: queue:work --tries=3
            'wait_ms'    => self::waited($job),
        ]]);
        $work->leftOut = self::statementsOfTheQueue($event->connectionName);
    }

    /** During a job Laravel also deletes it from its queue, or notes that it failed or how far its batch is: no work of the job. */
    private static function statementsOfTheQueue(string $connection): string
    {
        $tables = array_filter([
            config("queue.connections.{$connection}.driver") === 'database' ? config("queue.connections.{$connection}.table") : null,
            config('queue.failed.table') ?? 'failed_jobs',
            config('queue.batching.table') ?? 'job_batches',
        ], static fn (mixed $table): bool => is_string($table) && $table !== '');
        $names = implode('|', array_map(static fn (string $table): string => preg_quote($table, '/'), $tables));

        return "/\b(?:from|into|update)\s+(?:[\w\"`\[\]]+\.)?[\"`\[]?(?:{$names})\b/i";
    }

    /** The queue gives it up. The attempt can still go on, when the job said so itself. */
    public function failed(JobFailed $event): void
    {
        if (isset($this->running[$event->job])) {
            $this->reasons[$event->job] = $event->exception;
        }
    }

    /** JobAttempted always comes, and last. When the job's own failed() threw, it is the only one. */
    public function finish(JobProcessed|JobExceptionOccurred|JobAttempted $event): void
    {
        $job  = $event->job;
        $work = $this->running[$job] ?? null;
        if ($work === null) {
            return;
        }
        $isThrown = ! $event instanceof JobProcessed;
        if (! $isThrown && isset($this->reasons[$job])) {
            $this->recorder->error($this->reasons[$job]);   // $this->fail(...) in a job: Laravel reports it nowhere
        }
        if ($job->isReleased() || ($isThrown && ! $job instanceof SyncJob && ! $job->hasFailed() && ! $job->isDeleted())) {
            $work->step('job', 'released, to be tried again');
            $work->about['facts']['released'] = true;
        }
        // Not left to WeakMap: an exception can hold its job.
        unset($this->running[$job], $this->reasons[$job]);
        $this->recorder->finish($work, $isThrown || $job->hasFailed() ? 'failed' : 'ok', isReportedNext: $isThrown && ! $job instanceof SyncJob);
    }

    /** The worker kills itself after this, and nothing else runs. */
    public function timeout(JobTimedOut $event): void
    {
        if (isset($this->running[$event->job]) && (Worker::$killOnTimeout ?? true)) {
            // The queue has said already whether it gives the job up. If not, the job is tried again.
            $this->running[$event->job]->about['facts'] += ['timed_out' => true] + (isset($this->reasons[$event->job]) ? [] : ['released' => true]);
            // Made here, it has the place in the job that took so long.
            $this->recorder->error($this->reasons[$event->job] ?? TimeoutExceededException::forJob($event->job));
            $this->recorder->stop();
        }
    }

    /** How long the first attempt was in the queue, without the delay it was given. Of a later one nobody knows since when. */
    private static function waited(Job $job): ?float
    {
        $payload = $job->payload();
        $queued  = $payload[self::QUEUED] ?? null;
        if (! is_numeric($queued) || $job->attempts() !== 1 || $job instanceof SyncJob) {
            return null;
        }
        // Laravel 12 adds the delay that was given to the queue, as in Queue::later(), after the payload was stamped.
        $delay = $payload['delay'] ?? $payload[self::DELAY] ?? 0;

        return max(0, round((microtime(true) - $queued - (is_numeric($delay) ? $delay : 0)) * 1000, 1));
    }

    /** The class of the job, listener, mail or notification. Jobs are counted by it. */
    private static function nameOf(Job $job): string
    {
        $name  = $job->resolveName();
        $class = $job->payload()['data']['commandName'] ?? null;

        // A job can give itself a name with values in it: "Invoice 1234". A closure has nothing better: "Closure (web.php:31)".
        return ! is_string($class) || $class === CallQueuedClosure::class || class_exists($name) ? $name : $class;
    }
}
