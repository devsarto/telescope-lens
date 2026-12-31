<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use Carbon\Carbon;
use Cron\CronExpression;
use DevSarto\TelescopeLens\Jobs\SendAlertNoticeJob;
use DevSarto\TelescopeLens\Services\Alerts\AlertRules;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventFilter;
use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Support\Facades\DB;

/**
 * Every scheduled task the application defines: when it last ran, how long it
 * took, whether it failed — and whether it ran at all.
 *
 *   ok       the last run finished well
 *   failing  the last run failed (exit code, exception)
 *   missed   it should have started by now and has not
 *
 * Each change of state sends one notice (alert rules with `when => cron`).
 */
class CronMonitor
{
    use UsesTelescopeDatabase;

    public static function enabled(): bool
    {
        return (bool) config('telescope-lens.cron.enabled', true);
    }

    public function starting(ScheduledEvent $task): void
    {
        $values = ['last_started_at' => $this->now(), 'last_status' => 'running'];
        if ($task->runInBackground) {
            // Once two runs overlap, schedule:finish cannot identify either start.
            $values['background_overlap'] = DB::raw('background_runs > 0');
            $values['background_runs'] = DB::raw('background_runs + 1');
        }
        $this->touch($task, $values);
    }

    public function backgroundFinished(ScheduledEvent $task): void
    {
        // schedule:finish runs in a separate process and supplies no runtime.
        $this->finished($task, $this->endBackgroundRun($task));
    }

    private function endBackgroundRun(ScheduledEvent $task): ?float
    {
        $query = $this->telescopeQuery('telescope_lens_cron')->where('task_key', static::key($task));

        return $query->getConnection()->transaction(function () use ($query) {
            $row = (clone $query)->lockForUpdate()->first();
            if (! $row || ! $row->background_runs) {
                return null;
            }

            $query->decrement('background_runs');
            if ($row->background_overlap || ! $row->last_started_at) {
                return null;
            }

            return max(0, now()->timestamp - Carbon::parse($row->last_started_at)->timestamp);
        });
    }

    public function finished(ScheduledEvent $task, ?float $seconds): void
    {
        $exit = $task->exitCode;

        if ($exit !== null && (int) $exit !== 0) {
            $this->failed($task, "Exited with code {$exit}", $seconds);

            return;
        }

        $row = $this->touch($task, [
            'last_finished_at' => $this->now(),
            'last_duration_ms' => $seconds !== null ? (int) round($seconds * 1000) : null,
            'last_status'      => 'ok',
            'last_exit_code'   => $exit,
            'last_error'       => null,
            'failures_in_row'  => 0,
        ], countRun: true);

        $this->history($task, 'ok', $seconds);

        if ($row && $row->state !== 'ok') {
            $this->setState($row, 'ok', 'cron.recovered', "{$row->label} is running normally again",
                "The scheduled task \"{$row->label}\" finished successfully after being {$row->state} since {$row->state_changed_at}.");
        }
    }

    public function failed(ScheduledEvent $task, string $error, ?float $seconds = null): void
    {
        $error = EventFilter::scrubbing() ? app(Redactor::class)->mask($error) : $error;

        $row = $this->touch($task, [
            'last_finished_at' => $this->now(),
            'last_duration_ms' => $seconds !== null ? (int) round($seconds * 1000) : null,
            'last_status'      => 'failed',
            'last_exit_code'   => $task->exitCode,
            'last_error'       => mb_substr($error, 0, 500),
        ], countRun: true, failure: true);

        $this->history($task, 'failed', $seconds, $error);

        if ($row && $row->state !== 'failing') {
            $this->setState($row, 'failing', 'cron.failed', "Scheduled task failed: {$row->label}",
                "\"{$row->label}\" ({$row->expression}) failed: {$error}");
        }
    }

    public function executionFailed(ScheduledEvent $task, string $error): void
    {
        $this->failed($task, $error, $task->runInBackground ? $this->endBackgroundRun($task) : null);
    }

    public function skipped(ScheduledEvent $task): void
    {
        $this->touch($task, ['last_status' => 'skipped', 'last_skipped_at' => $this->now()]);
    }

    /** A task removed from the schedule, or rescheduled, leaves its old row for this long. */
    public const FORGET_AFTER_HOURS = 24;

    /**
     * Registers the tasks in the schedule and flags those that should have started and have not.
     *
     * @param  iterable<ScheduledEvent>  $tasks
     * @return list<string>  Labels of tasks newly marked as missed.
     */
    public function checkMissed(iterable $tasks): array
    {
        $missed = [];
        $seen   = 0;

        foreach ($tasks as $task) {
            // schedule:run never starts a task limited to other environments: nothing to watch here.
            if (! $task->runsInEnvironment(app()->environment())) {
                continue;
            }

            $seen++;
            try {
                $row = $this->touch($task, ['seen_in_schedule_at' => $this->now()]);
                $due = $row !== null ? $this->missedRunDueAt($task, $row) : null;
                if ($due !== null && $this->markMissed($row, $due)) {
                    $missed[] = $row->label;
                }
            } catch (\Throwable) {
                // An expression the library cannot read is not worth breaking the check for.
            }
        }

        // An empty list means the schedule was not loaded, not that every task is gone.
        if ($seen > 0) {
            $this->forgetRemovedTasks();
        }

        return $missed;
    }

    /** When the run that has not started was due; null when nothing is overdue. */
    private function missedRunDueAt(ScheduledEvent $task, object $row): ?Carbon
    {
        // During maintenance schedule:run starts only tasks that opted in.
        if (app()->isDownForMaintenance() && ! $task->runsInMaintenanceMode()) {
            return null;
        }

        $grace = max(1, (int) config('telescope-lens.cron.grace_minutes', 5));
        $tz    = $task->timezone ?: config('app.timezone');
        $due   = Carbon::instance((new CronExpression($task->expression))->getPreviousRunDate(now($tz)->subMinutes($grace), 0, true))
            ->setTimezone(config('app.timezone'));
        $last  = max($row->last_started_at, $row->last_skipped_at ?? null);

        // Monitoring began after that run was due: nothing to hold against it yet.
        $since = Carbon::parse($row->state_changed_at ?? $row->seen_in_schedule_at ?? $this->now());

        return $due->gt($since) && ($last === null || Carbon::parse($last)->lt($due)) ? $due : null;
    }

    private function markMissed(object $row, Carbon $due): bool
    {
        if ($row->state === 'missed') {
            return false;
        }

        $this->setState($row, 'missed', 'cron.missed', "Scheduled task did not run: {$row->label}",
            "\"{$row->label}\" ({$row->expression}) was due at {$due->format('Y-m-d H:i')} and has not started. Is the scheduler (schedule:run) running on this server?");

        return true;
    }

    /** Rows of tasks no longer in the schedule (removed, renamed or given a new time) go, with their runs. */
    private function forgetRemovedTasks(): void
    {
        $cutoff = now()->subHours(self::FORGET_AFTER_HOURS)->toDateTimeString();
        $keys   = $this->telescopeQuery('telescope_lens_cron')->where('seen_in_schedule_at', '<', $cutoff)->pluck('task_key')->all();

        if ($keys === []) {
            return;
        }

        $this->telescopeQuery('telescope_lens_cron')->whereIn('task_key', $keys)->delete();
        try {
            $this->telescopeQuery('telescope_lens_cron_runs')->whereIn('task_key', $keys)->delete();
        } catch (\Throwable) {
            // Not migrated yet: there are no runs to remove.
        }
    }

    /** Keeps the last `RUNS_KEPT` runs of each task. */
    public const RUNS_KEPT = 50;

    private function history(ScheduledEvent $task, string $status, ?float $seconds, ?string $error = null): void
    {
        try {
            $key = static::key($task);
            $this->telescopeQuery('telescope_lens_cron_runs')->insert([
                'task_key'    => $key,
                'started_at'  => now()->subMilliseconds((int) round(($seconds ?? 0) * 1000))->toDateTimeString(),
                'duration_ms' => $seconds !== null ? (int) round($seconds * 1000) : null,
                'status'      => $status,
                'error'       => $error !== null ? mb_substr($error, 0, 500) : null,
            ]);

            $keep = $this->telescopeQuery('telescope_lens_cron_runs')->where('task_key', $key)
                ->orderByDesc('id')->skip(self::RUNS_KEPT)->take(1)->value('id');
            if ($keep !== null) {
                $this->telescopeQuery('telescope_lens_cron_runs')->where('task_key', $key)->where('id', '<=', $keep)->delete();
            }
        } catch (\Throwable) {
            // Not migrated yet: the task's own row still says how it went.
        }
    }

    /** @return list<array> */
    public function all(): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v, config('app.timezone'))->toIso8601String() : null;

        $runs = [];
        try {
            foreach ($this->telescopeQuery('telescope_lens_cron_runs')->orderBy('id')->get() as $run) {
                $runs[$run->task_key][] = [
                    'at'          => $iso($run->started_at),
                    'duration_ms' => $run->duration_ms !== null ? (int) $run->duration_ms : null,
                    'status'      => $run->status,
                    'error'       => $run->error,
                ];
            }
        } catch (\Throwable) {
        }

        return $this->telescopeQuery('telescope_lens_cron')->orderBy('label')->get()->map(fn ($r) => [
            'runs_history'     => $runs[$r->task_key] ?? [],
            'label'            => $r->label,
            'expression'       => $r->expression,
            'state'            => $r->state,
            'state_changed_at' => $iso($r->state_changed_at),
            'last_started_at'  => $iso($r->last_started_at),
            'last_finished_at' => $iso($r->last_finished_at),
            'last_duration_ms' => $r->last_duration_ms !== null ? (int) $r->last_duration_ms : null,
            'last_status'      => $r->last_status,
            'last_error'       => $r->last_error,
            'runs'             => (int) $r->runs,
            'failures_in_row'  => (int) $r->failures_in_row,
        ])->all();
    }

    public static function key(ScheduledEvent $task): string
    {
        return sha1($task->expression . "\n" . static::label($task));
    }

    public static function label(ScheduledEvent $task): string
    {
        $label = (string) ($task->description ?: $task->command ?: static::callbackName($task));
        // `'/usr/bin/php8.4' 'artisan' reports:send` → `artisan reports:send`
        $label = preg_replace('/^.*?[\'"]?artisan[\'"]?\s+/', 'artisan ', $label) ?? $label;

        return mb_substr(trim($label), 0, 255);
    }

    /**
     * Names an unnamed callback task by where it is defined (`Closure at routes/console.php:12`),
     * so two of them on the same schedule keep separate rows.
     */
    private static function callbackName(ScheduledEvent $task): string
    {
        if (! $task instanceof CallbackEvent) {
            return 'Closure';
        }

        try {
            $callback = (fn () => $this->callback)->call($task);
            if (is_string($callback)) {
                return $callback;
            }
            if (is_object($callback) && ! $callback instanceof \Closure) {
                return $callback::class;
            }

            $function = new \ReflectionFunction(\Closure::fromCallable($callback));
            $file     = str_replace(base_path() . DIRECTORY_SEPARATOR, '', (string) $function->getFileName());

            return "Closure at {$file}:{$function->getStartLine()}";
        } catch (\Throwable) {
            return 'Closure';
        }
    }

    private function touch(ScheduledEvent $task, array $values, bool $countRun = false, bool $failure = false): ?object
    {
        $key   = static::key($task);
        $query = fn () => $this->telescopeQuery('telescope_lens_cron')->where('task_key', $key);

        $this->telescopeQuery('telescope_lens_cron')->insertOrIgnore([
            'task_key'         => $key,
            'label'            => static::label($task),
            'expression'       => mb_substr((string) $task->expression, 0, 100),
            'timezone'         => $task->timezone ? (string) $task->timezone : null,
            'state'            => 'ok',
            'state_changed_at' => $this->now(),
        ]);

        if ($countRun) {
            $values['runs'] = DB::raw('runs + 1');
        }
        if ($failure) {
            $values['failures_in_row'] = DB::raw('failures_in_row + 1');
        }

        $query()->update($values);

        return $query()->first();
    }

    private function setState(object $row, string $state, string $event, string $headline, string $text): void
    {
        $changed = $this->telescopeQuery('telescope_lens_cron')
            ->where('task_key', $row->task_key)->where('state', $row->state)
            ->update(['state' => $state, 'state_changed_at' => $this->now()]) === 1;

        if (! $changed || ! config('telescope-lens.alerts.enabled', true)) {
            return;
        }

        try {
            $channels = app(AlertRules::class)->noticeChannels('cron');
            if ($channels !== []) {
                SendAlertNoticeJob::dispatch(['event' => $event, 'headline' => $headline, 'text' => $text, 'key' => $row->task_key], $channels);
            }
        } catch (\Throwable) {
            // The state is recorded; the dashboard shows it.
        }
    }

    private function now(): string
    {
        return now()->toDateTimeString();
    }
}
