<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/** Reads the hourly job rollups back as per-job numbers, and the totals of all jobs. */
class JobsReport
{
    use UsesTelescopeDatabase;

    /** `attention`: failed for good first, then timed out, then retried, then the busiest. */
    public const SORTS = ['attention', 'last_failed_at', 'attempts', 'failed', 'failure_rate', 'retried', 'p50', 'p95', 'max_ms', 'wait_p50', 'wait_p95', 'max_wait_ms'];

    private const COUNTERS = ['attempts', 'processed', 'failed', 'released', 'timed_out', 'total_ms', 'waits', 'total_wait_ms'];

    public function __construct(private readonly PerformanceReport $performance) {}

    /**
     * One read of the rollups. The totals add the histograms of every job together: a
     * percentile of the whole is not an average of the jobs' percentiles.
     *
     * @return array{jobs: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    public function overview(int $hours = 24, string $sort = 'attention', ?string $environment = null): array
    {
        $rows = $this->telescopeQuery('telescope_lens_jobs')
            ->where('bucket', '>=', Period::since($hours)->toDateTimeString())
            ->when($environment, fn ($q) => $q->where('environment', $environment))
            ->get();

        $jobs  = [];
        $total = $this->empty();
        foreach ($rows as $row) {
            $key = $row->name . "\0" . $row->queue . "\0" . $row->connection;
            $jobs[$key] ??= ['name' => $row->name, 'queue' => $row->queue, 'connection' => $row->connection] + $this->empty();
            $this->accumulate($jobs[$key], $row);
            $this->accumulate($total, $row);
        }

        $out = array_map(fn (array $job) => [
            'name'       => $job['name'],
            'queue'      => $job['queue'],
            'connection' => $job['connection'],
        ] + $this->numbers($job), array_values($jobs));

        $sort = in_array($sort, self::SORTS, true) ? $sort : 'attention';
        usort($out, $sort === 'attention'
            ? fn ($a, $b) => [$b['failed'], $b['timed_out'], $b['retried'], $b['attempts']] <=> [$a['failed'], $a['timed_out'], $a['retried'], $a['attempts']]
            : fn ($a, $b) => ($b[$sort] ?? '') <=> ($a[$sort] ?? ''));

        return ['jobs' => $out, 'summary' => $this->numbers($total) + ['jobs' => count($jobs)]];
    }

    /** How many jobs (a class on a queue) failed for good in the period: the nav's count, without the histograms. */
    public function failing(int $hours = 24): int
    {
        return $this->telescopeQuery('telescope_lens_jobs')
            ->where('bucket', '>=', Period::since($hours)->toDateTimeString())
            ->where('failed', '>', 0)
            ->groupBy('name', 'queue', 'connection')
            ->get(['name', 'queue', 'connection'])
            ->count();
    }

    public function prune(int $days): int
    {
        return $days > 0
            ? $this->telescopeQuery('telescope_lens_jobs')->where('bucket', '<', now()->subDays($days)->toDateTimeString())->delete()
            : 0;
    }

    private function empty(): array
    {
        return array_fill_keys(self::COUNTERS, 0) + ['max_ms' => 0, 'max_wait_ms' => 0, 'h' => array_fill(0, 16, 0), 'w' => array_fill(0, 16, 0), 'last_failed_at' => null];
    }

    private function accumulate(array &$into, object $row): void
    {
        foreach (self::COUNTERS as $column) {
            $into[$column] += (int) $row->{$column};
        }
        $into['max_ms']      = max($into['max_ms'], (int) $row->max_ms);
        $into['max_wait_ms'] = max($into['max_wait_ms'], (int) $row->max_wait_ms);
        if ((int) $row->failed > 0) {
            $into['last_failed_at'] = max($into['last_failed_at'] ?? '', (string) $row->bucket);
        }
        for ($i = 0; $i < 16; $i++) {
            $into['h'][$i] += (int) $row->{'h' . $i};
            $into['w'][$i] += (int) $row->{'w' . $i};
        }
    }

    /** What a page shows of one job, or of all: waits are null when none was measured. */
    private function numbers(array $j): array
    {
        $finished = $j['processed'] + $j['failed'];
        $waited   = $j['waits'] > 0;

        return [
            'attempts'     => $j['attempts'],
            'processed'    => $j['processed'],
            'failed'       => $j['failed'],
            'released'     => $j['released'],
            'timed_out'    => $j['timed_out'],
            'retried'      => $j['released'] + $j['timed_out'],
            // Of the jobs that finished: a released attempt is tried again, so it is no failure yet.
            'failure_rate' => $finished ? round($j['failed'] / $finished * 100, 2) : 0.0,
            'avg_ms'       => $j['attempts'] ? (int) round($j['total_ms'] / $j['attempts']) : 0,
            'p50'          => $this->performance->percentile($j['h'], 0.50, $j['max_ms']),
            'p95'          => $this->performance->percentile($j['h'], 0.95, $j['max_ms']),
            'max_ms'       => $j['max_ms'],
            'waits'        => $j['waits'],
            'avg_wait_ms'  => $waited ? (int) round($j['total_wait_ms'] / $j['waits']) : null,
            'wait_p50'     => $waited ? $this->performance->percentile($j['w'], 0.50, $j['max_wait_ms']) : null,
            'wait_p95'     => $waited ? $this->performance->percentile($j['w'], 0.95, $j['max_wait_ms']) : null,
            'max_wait_ms'  => $waited ? $j['max_wait_ms'] : null,
            // The hour of the latest failure, from the hourly rows.
            'last_failed_at' => $j['last_failed_at'] ? \Carbon\Carbon::parse($j['last_failed_at'], config('app.timezone'))->toIso8601String() : null,
        ];
    }
}
