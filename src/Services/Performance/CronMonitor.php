<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use Carbon\Carbon;
use Cron\CronExpression;
use DevSarto\TelescopeLens\Jobs\SendAlertNoticeJob;
use DevSarto\TelescopeLens\Services\Alerts\AlertRules;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;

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
        $this->touch($task, ['last_started_at' => $this->now(), 'last_status' => 'running']);
    }

    public function finished(ScheduledEvent $task, float $seconds): void
    {
        $exit = $task->exitCode;

        if ($exit !== null && (int) $exit !== 0) {
            $this->failed($task, "Exited with code {$exit}", $seconds);

            return;
        }

        $row = $this->touch($task, [
            'last_finished_at' => $this->now(),
            'last_duration_ms' => (int) round($seconds * 1000),
            'last_status'      => 'ok',
            'last_exit_code'   => $exit,
            'last_error'       => null,
            'failures_in_row'  => 0,
        ], countRun: true);

        if ($row && $row->state !== 'ok') {
            $this->setState($row, 'ok', 'cron.recovered', "{$row->label} is running normally again",
                "The scheduled task \"{$row->label}\" finished successfully after being {$row->state} since {$row->state_changed_at}.");
        }
    }

    public function failed(ScheduledEvent $task, string $error, ?float $seconds = null): void
    {
        $row = $this->touch($task, array_filter([
            'last_finished_at' => $this->now(),
            'last_duration_ms' => $seconds !== null ? (int) round($seconds * 1000) : null,
            'last_status'      => 'failed',
            'last_exit_code'   => $task->exitCode,
            'last_error'       => mb_substr($error, 0, 500),
        ], fn ($v) => $v !== null), countRun: true, failure: true);

        if ($row && $row->state !== 'failing') {
            $this->setState($row, 'failing', 'cron.failed', "Scheduled task failed: {$row->label}",
                "\"{$row->label}\" ({$row->expression}) failed: {$error}");
        }
    }

    public function skipped(ScheduledEvent $task): void
    {
        $this->touch($task, ['last_status' => 'skipped']);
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
                $due     = Carbon::instance($cron->getPreviousRunDate(now($tz), 0, true))->setTimezone(config('app.timezone'));
                $started = $row->last_started_at ? Carbon::parse($row->last_started_at) : null;

                // Monitoring began after that run was due: nothing to hold against it yet.
                $since = Carbon::parse($row->state_changed_at ?? $row->seen_in_schedule_at ?? $this->now());

                if ($due->copy()->addMinutes($grace)->isPast() && $due->gte($since)
                    && ($started === null || $started->lt($due)) && $row->state !== 'missed') {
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

    /** @return list<array> */
    public function all(): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v, config('app.timezone'))->toIso8601String() : null;

        return $this->telescopeQuery('telescope_lens_cron')->orderBy('label')->get()->map(fn ($r) => [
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
            $values['runs'] = \Illuminate\Support\Facades\DB::raw('runs + 1');
        }
        if ($failure) {
            $values['failures_in_row'] = \Illuminate\Support\Facades\DB::raw('failures_in_row + 1');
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
