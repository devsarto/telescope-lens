<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/** Reads the hourly HTTP and query rollups back: per host, and per query pattern. */
class WorkReport
{
    use UsesTelescopeDatabase;

    public const HOST_SORTS  = ['calls', 'failed', 'failure_rate', 'p50', 'p95', 'max_ms', 'last_failed_at'];
    public const QUERY_SORTS = ['total_ms', 'executions', 'per_run', 'p95', 'max_ms', 'n_plus_one'];

    public function __construct(private readonly PerformanceReport $performance) {}

    /** @return array{hosts: list<array<string, mixed>>, summary: array<string, mixed>} */
    public function hosts(int $hours = 24, string $sort = 'failed', ?string $environment = null): array
    {
        $hosts = [];
        $total = $this->emptyHost();
        foreach ($this->rows('telescope_lens_http', $hours, $environment) as $row) {
            $hosts[$row->host] ??= ['host' => $row->host] + $this->emptyHost();
            foreach ([&$hosts[$row->host], &$total] as &$into) {
                foreach (['calls', 'responses', 'server_errors', 'client_errors', 'connection_errors', 'total_ms'] as $c) {
                    $into[$c] += (int) $row->{$c};
                }
                $into['max_ms'] = max($into['max_ms'], (int) $row->max_ms);
                for ($i = 0; $i < 16; $i++) {
                    $into['h'][$i] += (int) $row->{'h' . $i};
                }
                if ((int) $row->server_errors + (int) $row->connection_errors > 0) {
                    $into['last_failed_at'] = max($into['last_failed_at'] ?? '', (string) $row->bucket);
                }
            }
            unset($into);
        }

        $out = array_map(fn (array $h) => ['host' => $h['host']] + $this->hostNumbers($h), array_values($hosts));

        // Failing first: by failed calls, then by how many of its calls failed.
        $out = $sort === 'failed' || ! in_array($sort, self::HOST_SORTS, true)
            ? $this->sortedBy($out, fn ($h) => [$h['failed'], $h['failure_rate'], $h['calls']])
            : $this->sorted($out, $sort, self::HOST_SORTS, 'failed');

        return ['hosts' => $out, 'summary' => $this->hostNumbers($total) + ['hosts' => count($hosts)]];
    }

    /**
     * The period's query patterns, cut to the first `$limit` in the order asked for: the page
     * sends its sort, so what it lists is the top of that order and not of another.
     *
     * @return array{sort: string, direction: string, queries: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    public function queries(int $hours = 24, string $sort = 'total_ms', ?string $environment = null, int $limit = 100, bool $ascending = false): array
    {
        $patterns = [];
        $total    = ['executions' => 0, 'runs' => 0, 'n_plus_one' => 0, 'total_us' => 0];
        foreach ($this->rows('telescope_lens_queries', $hours, $environment) as $row) {
            $p = &$patterns[$row->hash];
            $p ??= ['hash' => $row->hash, 'sql' => $row->sql, 'connection' => $row->connection, 'location' => $row->location, 'family_hash' => $row->family_hash,
                'executions' => 0, 'runs' => 0, 'n_plus_one' => 0, 'total_us' => 0, 'max_ms' => 0, 'h' => array_fill(0, 16, 0)];
            foreach (['executions', 'runs', 'n_plus_one', 'total_us'] as $c) {
                $p[$c]     += (int) $row->{$c};
                $total[$c] += (int) $row->{$c};
            }
            $p['max_ms']        = max($p['max_ms'], (int) $row->max_ms);
            $p['location']    ??= $row->location;
            $p['family_hash'] ??= $row->family_hash;
            for ($i = 0; $i < 16; $i++) {
                $p['h'][$i] += (int) $row->{'h' . $i};
            }
            unset($p);
        }

        $out = array_map(fn (array $p) => [
            'hash'        => $p['hash'],
            'sql'         => $p['sql'],
            'connection'  => $p['connection'],
            'location'    => $p['location'],
            'family_hash' => $p['family_hash'],
            'executions'  => $p['executions'],
            'runs'        => $p['runs'],
            'per_run'     => $p['runs'] ? round($p['executions'] / $p['runs'], 1) : 0,
            'n_plus_one'  => $p['n_plus_one'],
            'total_ms'    => round($p['total_us'] / 1000, 1),
            'avg_ms'      => $p['executions'] ? round($p['total_us'] / 1000 / $p['executions'], 2) : 0,
            'p50'         => $this->estimate($p['h'], 0.50, $p['max_ms']),
            'p95'         => $this->estimate($p['h'], 0.95, $p['max_ms']),
            'max_ms'      => $p['max_ms'],
        ], array_values($patterns));

        // The list is cut to its first rows in this order: `sort` and `direction` say which, `summary.patterns` how many there are.
        $sort = in_array($sort, self::QUERY_SORTS, true) ? $sort : 'total_ms';
        $out  = $this->sorted($out, $sort, self::QUERY_SORTS, 'total_ms');

        return [
            'sort'      => $sort,
            'direction' => $ascending ? 'asc' : 'desc',
            'queries'   => array_slice($ascending ? array_reverse($out) : $out, 0, max(1, min($limit, 500))),
            'summary' => [
                'executions' => $total['executions'],
                'runs'       => $total['runs'],
                'n_plus_one' => $total['n_plus_one'],
                'total_ms'   => round($total['total_us'] / 1000, 1),
                'patterns'   => count($patterns),
            ],
        ];
    }

    public function prune(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }
        $before = now()->subDays($days)->toDateTimeString();

        return $this->telescopeQuery('telescope_lens_http')->where('bucket', '<', $before)->delete()
            + $this->telescopeQuery('telescope_lens_queries')->where('bucket', '<', $before)->delete();
    }

    private function rows(string $table, int $hours, ?string $environment): \Illuminate\Support\Collection
    {
        return $this->telescopeQuery($table)
            ->where('bucket', '>=', Period::since($hours)->toDateTimeString())
            ->when($environment, fn ($q) => $q->where('environment', $environment))
            ->get();
    }

    private function emptyHost(): array
    {
        return ['calls' => 0, 'responses' => 0, 'server_errors' => 0, 'client_errors' => 0, 'connection_errors' => 0, 'total_ms' => 0, 'max_ms' => 0, 'h' => array_fill(0, 16, 0), 'last_failed_at' => null];
    }

    /** A call failed when the host answered 5xx or did not answer: a 4xx is the caller's doing. */
    private function hostNumbers(array $h): array
    {
        $failed = $h['server_errors'] + $h['connection_errors'];
        $timed  = array_sum($h['h']);   // answers whose time the client measured

        return [
            'calls'             => $h['calls'],
            'failed'            => $failed,
            'server_errors'     => $h['server_errors'],
            'client_errors'     => $h['client_errors'],
            'connection_errors' => $h['connection_errors'],
            'failure_rate'      => $h['calls'] ? round($failed / $h['calls'] * 100, 2) : 0.0,
            'avg_ms'            => $timed ? (int) round($h['total_ms'] / $timed) : null,
            'p50'               => $timed ? $this->estimate($h['h'], 0.50, $h['max_ms']) : null,
            'p95'               => $timed ? $this->estimate($h['h'], 0.95, $h['max_ms']) : null,
            'max_ms'            => $timed ? $h['max_ms'] : null,
            'last_failed_at'    => $this->iso($h['last_failed_at']),
        ];
    }

    private function sorted(array $rows, string $sort, array $allowed, string $default): array
    {
        $sort = in_array($sort, $allowed, true) ? $sort : $default;
        usort($rows, fn ($a, $b) => ($b[$sort] ?? -1) <=> ($a[$sort] ?? -1));

        return $rows;
    }

    /**
     * A percentile from the histogram, never past the slowest measured: queries mostly take
     * under a millisecond, all in the first bucket (0-25 ms), where interpolating alone would
     * read 24 ms for a 0.4 ms query.
     */
    private function estimate(array $histogram, float $p, int $max): int
    {
        return min($max, $this->performance->percentile($histogram, $p, $max));
    }

    private function sortedBy(array $rows, \Closure $key): array
    {
        usort($rows, fn ($a, $b) => $key($b) <=> $key($a));

        return $rows;
    }

    private function iso(?string $bucket): ?string
    {
        return $bucket ? \Carbon\Carbon::parse($bucket, config('app.timezone'))->toIso8601String() : null;
    }
}
