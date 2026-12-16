<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use Carbon\Carbon;
use Cron\CronExpression;
use DevSarto\TelescopeLens\Jobs\SendAlertNoticeJob;
use DevSarto\TelescopeLens\Services\Alerts\AlertRules;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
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

    /**
     * Registers the tasks in the schedule and flags those that should have started and have not.
     *
     * @param  iterable<ScheduledEvent>  $tasks
     * @return list<string>  Labels of tasks newly marked as missed.
     */
    public function checkMissed(iterable $tasks): array
    {
        $grace  = max(1, (int) config('telescope-lens.cron.grace_minutes', 5));
        $missed = [];

        foreach ($tasks as $task) {
            try {
                $row = $this->touch($task, ['seen_in_schedule_at' => $this->now()]);
                if ($row === null) {
                    continue;
                }

                $tz      = $task->timezone ?: config('app.timezone');
                $cron    = new CronExpression($task->expression);
                $due     = Carbon::instance($cron->getPreviousRunDate(now($tz)->subMinutes($grace), 0, true))->setTimezone(config('app.timezone'));
                $last    = max($row->last_started_at, $row->last_skipped_at ?? null);

                // Monitoring began after that run was due: nothing to hold against it yet.
                $since = Carbon::parse($row->state_changed_at ?? $row->seen_in_schedule_at ?? $this->now());

                if ($due->gt($since)
                    && ($last === null || Carbon::parse($last)->lt($due)) && $row->state !== 'missed') {
                    $this->setState($row, 'missed', 'cron.missed', "Scheduled task did not run: {$row->label}",
                        "\"{$row->label}\" ({$row->expression}) was due at {$due->format('Y-m-d H:i')} and has not started. Is the scheduler (schedule:run) running on this server?");
                    $missed[] = $row->label;
                }
            } catch (\Throwable) {
                // An expression the library cannot read is not worth breaking the check for.
            }
        }

        return $missed;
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
        $label = (string) ($task->description ?: $task->command ?: 'Closure');
        // `'/usr/bin/php8.4' 'artisan' reports:send` → `artisan reports:send`
        $label = preg_replace('/^.*?[\'"]?artisan[\'"]?\s+/', 'artisan ', $label) ?? $label;

        return mb_substr(trim($label), 0, 255);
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
