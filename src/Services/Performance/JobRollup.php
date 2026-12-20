<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use DevSarto\TelescopeLens\TelescopeLens;
use Laravel\Telescope\Telescope;

/**
 * Adds each attempt of a queued job to its job's hourly rollup (`telescope_lens_jobs`): how it
 * ended, how long it ran, and how long it waited on the queue when that is known (a first
 * attempt queued while Telescope recorded; never a sync job, which does not wait). One write
 * per attempt, recorded by JobTracer when the attempt ends.
 *
 * On with the per-route rollups (`performance.enabled`); agents skip it, as they skip those.
 */
class JobRollup
{
    /** How an attempt can end; each is a counter column. */
    public const OUTCOMES = ['processed', 'failed', 'released', 'timed_out'];

    public function __construct(private readonly HourlyRollup $rollup) {}

    public static function enabled(): bool
    {
        return PerformanceRecorder::enabled() && TelescopeLens::mode() !== 'agent';
    }

    public function record(string $name, string $queue, string $connection, string $outcome, float $runMs, ?float $waitMs): void
    {
        if (! self::enabled() || ! in_array($outcome, self::OUTCOMES, true)) {
            return;
        }

        $run = (int) round($runMs);
        $add = ['attempts' => 1, $outcome => 1, 'total_ms' => $run, 'h' . HourlyRollup::bucket($run) => 1];
        $max = ['max_ms' => $run];
        if ($waitMs !== null) {
            $wait = (int) round($waitMs);
            $add += ['waits' => 1, 'total_wait_ms' => $wait, 'w' . HourlyRollup::bucket($wait) => 1];
            $max['max_wait_ms'] = $wait;
        }

        // Not a query of the job's: Telescope would record it in the job's run.
        Telescope::withoutRecording(fn () => $this->rollup->add('telescope_lens_jobs', [
            'app'         => '',
            'environment' => mb_substr((string) app()->environment(), 0, 50),
            'name'        => mb_substr($name, 0, 255),
            'queue'       => mb_substr($queue, 0, 100),
            'connection'  => mb_substr($connection, 0, 50),
            'bucket'      => now()->startOfHour()->toDateTimeString(),
        ], $add, $max));
    }
}
