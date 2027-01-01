<?php

namespace Lens\Laravel;

use Closure;
use DateTimeZone;
use Illuminate\Console\Application;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Str;
use ReflectionFunction;
use ReflectionProperty;
use RuntimeException;
use WeakMap;

/**
 * Follows the scheduled tasks. The scheduler says whether a task ran and how it ended. An artisan command that it starts
 * is a program of its own, and says itself what it did, as the kind "command". The two share a trace, as a request and
 * its jobs do.
 */
final class Crons
{
    private const STARTED_AT = 'LENS_STARTED_AT';

    /** @var WeakMap<Event, Work> */
    private WeakMap $running;

    /** @param list<string> $ignore artisan commands */
    public function __construct(private readonly Recorder $recorder, private readonly array $ignore)
    {
        $this->running = new WeakMap;
    }

    public function start(ScheduledTaskStarting $event): void
    {
        $this->running[$event->task] = $work = $this->begin($event->task);
        // The program that the scheduler starts now gets these.
        $_ENV[Recorder::TRACE]  = $work->about['trace'];
        $_ENV[Recorder::TOLD]   = sys_get_temp_dir() . "/lens-told-{$work->about['trace']}";
        $_ENV[self::STARTED_AT] = (string) $work->startedAt;
    }

    public function finish(ScheduledTaskFinished|ScheduledTaskFailed $event): void
    {
        $task     = $event->task;
        $isFailed = $event instanceof ScheduledTaskFailed;
        $work     = $this->running[$task] ?? null;
        if ($work === null) {
            if ($isFailed && $task->exitCode !== 0) {
                $this->recorder->ignore($event->exception);   // Laravel 12 and 13 make one of the exit code: see tell()
            }

            return;
        }
        $told = $_ENV[Recorder::TOLD];
        unset($this->running[$task], $_ENV[Recorder::TRACE], $_ENV[Recorder::TOLD], $_ENV[self::STARTED_AT]);

        // Its last run is not over yet, see withoutOverlapping(). Before Laravel 13 only the missing exit code tells.
        $isSkipped = ! $isFailed && ($task->skippedBecauseOverlapping ?? ($task->exitCode === null && ! $task->runInBackground));
        if ($task->runInBackground && ! $isFailed && ! $isSkipped) {
            $this->recorder->end($work);   // it only began: see finishInBackground()
        } elseif ($isFailed || $isSkipped) {
            $this->close($work, $task, $isSkipped ? 'skipped' : 'failed');
            @unlink($told);
        } else {
            $this->close($work, $task, $task->exitCode === 0 ? 'ok' : 'failed');
            $this->tell($task, $told);
        }
    }

    /** In another process, which the shell starts after the task: `artisan schedule:finish`. It has the same environment. */
    public function finishInBackground(ScheduledBackgroundTaskFinished $event): void
    {
        $startedAt = getenv(self::STARTED_AT);
        $work      = $this->begin($event->task, is_numeric($startedAt) ? (float) $startedAt : null);
        $this->close($work, $event->task, $event->task->exitCode === 0 ? 'ok' : 'failed');
        $this->tell($event->task, (string) getenv(Recorder::TOLD));
    }

    private function close(Work $work, Event $task, string $outcome): void
    {
        if ($this->isIgnored($task)) {
            $this->recorder->end($work);
        } else {
            $this->recorder->finish($work, $outcome, isReportedNext: true);
        }
    }

    /**
     * One failure is one error. Either the program told it itself, or nobody did, as after exit(1) or `return 1`: then it
     * is told here. Laravel 11 says nothing about an exit code, and the later ones do not know what the program told.
     */
    private function tell(Event $task, string $told): void
    {
        $code     = $task->exitCode;
        $isKilled = $code > 128 && $code < 255;   // 128 and the number of the signal. What it told before is something else
        if ($code !== 0 && ($isKilled || ! is_file($told))) {
            $this->recorder->error(new RuntimeException('Scheduled task [' . self::nameOf($task) . "] failed with exit code {$code}."));
        }
        $this->recorder->settle();   // no other error comes
        @unlink($told);
    }

    public function skip(ScheduledTaskSkipped $event): void
    {
        // Another server ran it, and tells.
        if (($event->reason->name ?? null) !== 'RanOnAnotherServer' && ! $this->isIgnored($event->task)) {
            $this->recorder->finish($this->begin($event->task), 'skipped');
        }
    }

    /** lens:start runs every minute. */
    private function isIgnored(Event $task): bool
    {
        return Str::is(['lens:*', ...$this->ignore], explode(' ', self::commandOf($task))[0]);
    }

    private function begin(Event $task, ?float $startedAt = null): Work
    {
        $zone = $task->timezone;

        return $this->recorder->begin(['kind' => 'cron', 'name' => self::nameOf($task), 'facts' => [
            'expression' => $task->expression,
            'time_zone'  => $zone instanceof DateTimeZone ? $zone->getName() : $zone,
        ]], $startedAt);
    }

    private static function commandOf(Event $task): string
    {
        return trim(str_replace(Application::formatCommandString(''), '', (string) $task->command));
    }

    /** Its name or description, or else what it runs. Two tasks can run one command, so its options are part of it. */
    private static function nameOf(Event $task): string
    {
        if (is_string($task->description) && $task->description !== '') {
            return $task->description;
        }
        if (! $task instanceof CallbackEvent) {
            return self::commandOf($task);
        }
        $callback = (new ReflectionProperty(CallbackEvent::class, 'callback'))->getValue($task);
        if ($callback instanceof Closure) {
            $function = new ReflectionFunction($callback);

            return 'Closure (' . basename((string) $function->getFileName()) . ':' . $function->getStartLine() . ')';
        }
        if (is_array($callback)) {
            return implode('@', array_map(static fn (mixed $part): string => is_object($part) ? $part::class : (string) $part, $callback));
        }

        return is_object($callback) ? $callback::class : (string) $callback;
    }
}
