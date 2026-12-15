<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/** Reads the hourly rollups back as per-route numbers. */
class PerformanceReport
{
    use UsesTelescopeDatabase;

    /** @return list<array{method: string, route: string, count: int, rpm: float, error_rate: float, avg_ms: int, p50: int, p95: int, p99: int, max_ms: int, queries_per_request: float}> */
    public function routes(int $hours = 24, string $sort = 'p95', ?string $environment = null, ?string $app = null): array
    {
        $hours = max(1, min($hours, 24 * 30));
        $rows  = $this->telescopeQuery('telescope_lens_perf')
            ->where('bucket', '>=', now()->startOfHour()->subHours($hours - 1)->toDateTimeString())
            ->when($environment, fn ($q) => $q->where('environment', $environment))
            ->when($app !== null && $app !== '', fn ($q) => $q->where('app', $app))
            ->get();

        $routes = [];
        foreach ($rows as $row) {
            $key = $row->method . ' ' . $row->route;
            $r   = &$routes[$key];
            $r ??= ['method' => $row->method, 'route' => $row->route, 'count' => 0, 'errors' => 0, 'total_ms' => 0, 'max_ms' => 0, 'queries' => 0, 'h' => array_fill(0, 16, 0)];
            $r['count']    += (int) $row->count;
            $r['errors']   += (int) $row->errors;
            $r['total_ms'] += (int) $row->total_ms;
            $r['queries']  += (int) $row->queries;
            $r['max_ms']    = max($r['max_ms'], (int) $row->max_ms);
            for ($i = 0; $i < 16; $i++) {
                $r['h'][$i] += (int) $row->{'h' . $i};
            }
            unset($r);
        }

        $out = array_map(fn ($r) => [
            'method'              => $r['method'],
            'route'               => $r['route'],
            'count'               => $r['count'],
            'rpm'                 => round($r['count'] / ($hours * 60), 2),
            'error_rate'          => $r['count'] ? round($r['errors'] / $r['count'] * 100, 2) : 0.0,
            'avg_ms'              => $r['count'] ? (int) round($r['total_ms'] / $r['count']) : 0,
            'p50'                 => $this->percentile($r['h'], 0.50, $r['max_ms']),
            'p95'                 => $this->percentile($r['h'], 0.95, $r['max_ms']),
            'p99'                 => $this->percentile($r['h'], 0.99, $r['max_ms']),
            'max_ms'              => $r['max_ms'],
            'queries_per_request' => $r['count'] ? round($r['queries'] / $r['count'], 1) : 0.0,
        ], array_values($routes));

        $sort = in_array($sort, ['p50', 'p95', 'p99', 'count', 'error_rate', 'avg_ms', 'max_ms'], true) ? $sort : 'p95';
        usort($out, fn ($a, $b) => $b[$sort] <=> $a[$sort]);

        return $out;
    }

    /**
     * Estimated from the histogram: the upper bound of the bucket where the percentile falls,
     * interpolated within that bucket. Never above the slowest request seen.
     */
    public function percentile(array $histogram, float $p, int $max): int
    {
        $total = array_sum($histogram);
        if ($total === 0) {
            return 0;
        }

        $target = $p * $total;
        $seen   = 0;
        $bounds = PerformanceRecorder::BUCKETS;

        foreach ($histogram as $i => $n) {
            if ($n > 0 && $seen + $n >= $target) {
                $low  = $i === 0 ? 0 : $bounds[$i - 1];
                $high = $bounds[$i] ?? max($max, $low);

                return (int) min($max ?: $high, round($low + ($high - $low) * (($target - $seen) / $n)));
            }
            $seen += $n;
        }

        return $max;
    }

    public function prune(int $days): int
    {
        return $days > 0
            ? $this->telescopeQuery('telescope_lens_perf')->where('bucket', '<', now()->subDays($days)->toDateTimeString())->delete()
            : 0;
    }
}
