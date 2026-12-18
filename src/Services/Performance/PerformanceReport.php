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
        return $this->overview($hours, $sort, $environment, $app)['routes'];
    }

    /**
     * The routes, and the totals of all of them, from one read of the rollups. The totals are
     * counted from the same rows, with the 16 histogram buckets of every route added together:
     * a percentile of the whole is not an average of the routes' percentiles.
     *
     * @return array{routes: list<array>, summary: array{count: int, errors: int, error_rate: float, rpm: float, p50: int, p95: int, p99: int, max_ms: int, queries: int, queries_per_request: float, routes: int}}
     */
    public function overview(int $hours = 24, string $sort = 'p95', ?string $environment = null, ?string $app = null): array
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

        $total = ['count' => 0, 'errors' => 0, 'queries' => 0, 'max_ms' => 0, 'h' => array_fill(0, 16, 0)];
        foreach ($routes as $r) {
            $total['count']   += $r['count'];
            $total['errors']  += $r['errors'];
            $total['queries'] += $r['queries'];
            $total['max_ms']   = max($total['max_ms'], $r['max_ms']);
            for ($i = 0; $i < 16; $i++) {
                $total['h'][$i] += $r['h'][$i];
            }
        }

        return [
            'routes'  => $out,
            'summary' => [
                'count'               => $total['count'],
                'errors'              => $total['errors'],
                'error_rate'          => $total['count'] ? round($total['errors'] / $total['count'] * 100, 2) : 0.0,
                'rpm'                 => round($total['count'] / ($hours * 60), 2),
                'p50'                 => $this->percentile($total['h'], 0.50, $total['max_ms']),
                'p95'                 => $this->percentile($total['h'], 0.95, $total['max_ms']),
                'p99'                 => $this->percentile($total['h'], 0.99, $total['max_ms']),
                'max_ms'              => $total['max_ms'],
                'queries'             => $total['queries'],
                'queries_per_request' => $total['count'] ? round($total['queries'] / $total['count'], 1) : 0.0,
                'routes'              => count($routes),
            ],
        ];
    }

    /**
     * Traffic and response time over time, for the charts: one point per hour, or per
     * three hours past two days so a week stays readable. Short periods still show a
     * day, since the rollups are hourly.
     *
     * @return array{step_hours: int, points: list<array{at: string, count: int, errors: int, error_rate: float, p50: int, p95: int, p99: int}>}
     */
    public function series(int $hours = 24, ?string $method = null, ?string $route = null, ?string $environment = null, ?string $app = null): array
    {
        $hours = max(24, min($hours, 24 * 30));
        $step  = $hours > 48 ? ($hours > 24 * 7 ? 12 : 3) : 1;
        $start = now()->startOfHour()->subHours($hours - 1);
        $firstPoint = $start->copy()->subHours($start->hour % $step);

        $rows = $this->telescopeQuery('telescope_lens_perf')
            ->where('bucket', '>=', $start->toDateTimeString())
            ->when($method, fn ($q) => $q->where('method', $method))
            ->when($route, fn ($q) => $q->where('route', $route))
            ->when($environment, fn ($q) => $q->where('environment', $environment))
            ->when($app !== null && $app !== '', fn ($q) => $q->where('app', $app))
            ->get();

        $points = [];
        $end = now();
        for ($at = $firstPoint; $at->lte($end); $at = $at->addHours($step)) {
            $points[$at->format('Y-m-d H')] = ['at' => $at->toIso8601String(), 'count' => 0, 'errors' => 0, 'max_ms' => 0, 'h' => array_fill(0, 16, 0)];
        }

        foreach ($rows as $row) {
            $at  = \Illuminate\Support\Carbon::parse($row->bucket);
            $at->subHours($at->hour % $step);
            $key = $at->format('Y-m-d H');
            if (! isset($points[$key])) {
                continue;
            }
            $p = &$points[$key];
            $p['count']  += (int) $row->count;
            $p['errors'] += (int) $row->errors;
            $p['max_ms']  = max($p['max_ms'], (int) $row->max_ms);
            for ($i = 0; $i < 16; $i++) {
                $p['h'][$i] += (int) $row->{'h' . $i};
            }
            unset($p);
        }

        return [
            'step_hours' => $step,
            'points'     => array_map(fn ($p) => [
                'at'         => $p['at'],
                'count'      => $p['count'],
                'errors'     => $p['errors'],
                'error_rate' => $p['count'] ? round($p['errors'] / $p['count'] * 100, 2) : 0.0,
                'p50'        => $this->percentile($p['h'], 0.50, $p['max_ms']),
                'p95'        => $this->percentile($p['h'], 0.95, $p['max_ms']),
                'p99'        => $this->percentile($p['h'], 0.99, $p['max_ms']),
            ], array_values($points)),
        ];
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
