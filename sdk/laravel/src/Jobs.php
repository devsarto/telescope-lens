<?php

namespace Lens\Laravel;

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

    /** @return array<string, string> what is added to the payload of a new job. All its attempts share it */
    public function stamp(): array
    {
        return [self::TRACE => $this->recorder->trace()];
    }

    public function start(JobProcessing $event): void
    {
        $job  = $event->job;
        $name = self::nameOf($job);
        if (Str::is($this->ignore, $name)) {
            return;
        }
        $this->running[$job] = $this->recorder->begin(['kind' => 'job', 'name' => $name, 'trace' => $job->payload()[self::TRACE] ?? null, 'facts' => [
            'queue'      => basename((string) $job->getQueue()),   // of Amazon's queues the name is an address
            'connection' => $event->connectionName,
            'attempt'    => $job->attempts(),
            'max_tries'  => $job->maxTries(),   // null when only the worker knows: queue:work --tries=3
        ]]);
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
        }
        // Not left to WeakMap: an exception can hold its job.
        unset($this->running[$job], $this->reasons[$job]);
        $this->recorder->finish($work, $isThrown || $job->hasFailed() ? 'failed' : 'ok', isReportedNext: $isThrown && ! $job instanceof SyncJob);
    }

    /** The worker kills itself after this, and nothing else runs. */
    public function timeout(JobTimedOut $event): void
    {
        if (isset($this->running[$event->job]) && (Worker::$killOnTimeout ?? true)) {
            // Made here, it has the place in the job that took so long.
            $this->recorder->error($this->reasons[$event->job] ?? TimeoutExceededException::forJob($event->job));
            $this->recorder->stop();
        }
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
