<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use DevSarto\TelescopeLens\Services\Issues\Capture\Capturer;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventBuilder;
use DevSarto\TelescopeLens\Services\Issues\IssueFingerprinter;
use DevSarto\TelescopeLens\TelescopeLens;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Times each web request and watches its queries, in memory, then at the end:
 *
 *   • adds the request to its route's hourly rollup (count, errors, time histogram);
 *   • records a performance issue when the request was slow, a query was slow, or the
 *     same query ran many times over (N+1).
 *
 * Off by default (`performance.enabled`). When on, a sample rate keeps the cost to
 * one UPDATE for the sampled requests; the issue checks look at every request.
 */
class PerformanceRecorder
{
    use UsesTelescopeDatabase;

    /** Upper bounds of the histogram buckets, in ms. h15 holds everything slower. */
    public const BUCKETS = [25, 50, 100, 200, 300, 500, 750, 1000, 1500, 2000, 3000, 5000, 8000, 13000, 20000];

    private ?float $startedAt = null;

    /** @var array<string, array{sql: string, count: int, ms: float, where: ?array}> */
    private array $queries = [];

    private int $queryCount = 0;

    /** @var list<array{sql: string, ms: float, where: ?array}> */
    private array $slowQueries = [];

    private ?array $response = null;

    public static function enabled(): bool
    {
        return (bool) config('telescope-lens.performance.enabled', false);
    }


    public function query(string $sql, float $ms, ?string $connection = null): void
    {
        if (str_contains($sql, 'telescope_')) {
            return;   // Telescope's and the package's own work
        }

        $this->queryCount++;
        $key = $this->normalise($sql);

        if (! isset($this->queries[$key])) {
            if (count($this->queries) >= 500) {
                return;
            }
            $this->queries[$key] = ['sql' => $key, 'count' => 0, 'ms' => 0.0, 'where' => null];
        }

        $entry = &$this->queries[$key];
        $entry['count']++;
        $entry['ms'] += $ms;

        // The call site is looked up once, when the pattern first looks like N+1: a backtrace
        // per query would cost more than the query.
        if ($entry['count'] === $this->nPlusOneThreshold()) {
            $entry['where'] = $this->callSite();
        }

        $slow = (int) config('telescope-lens.performance.slow_query_ms', 1000);
        if ($slow > 0 && $ms >= $slow && count($this->slowQueries) < 5) {
            $this->slowQueries[] = ['sql' => $key, 'ms' => $ms, 'where' => $this->callSite()];
        }
    }

    /**
     * @param  string|null  $route      The route's URI pattern (`/orders/{order}`). Null when no
     *                                  route matched: random 404 paths are not worth a row each.
     * @param  float|null   $startedAt  When the request reached PHP.
     */
    public function responded(int $status, ?string $method, ?string $route, ?float $startedAt): void
    {
        $this->response  = ['status' => $status, 'method' => $method, 'route' => $route];
        $this->startedAt = $startedAt;
    }

    /** End of the request: write the rollup and raise performance issues. Never throws. */
    public function flush(): void
    {
        if ($this->startedAt === null || $this->response === null || $this->response['route'] === null) {
            $this->reset();

            return;
        }

        $ms = (int) round((microtime(true) - $this->startedAt) * 1000);

        try {
            if (TelescopeLens::mode() !== 'agent' && $this->sampled()) {
                $this->rollup($ms);
            }
        } catch (\Throwable) {
            // A missing table or a lost connection costs the sample, nothing else.
        }

        try {
            if (config('telescope-lens.performance.issues', true)) {
                $this->raiseIssues($ms);
            }
        } catch (\Throwable) {
        }

        $this->reset();
    }

    public function reset(): void
    {
        $this->startedAt   = null;
        $this->queries     = [];
        $this->queryCount  = 0;
        $this->slowQueries = [];
        $this->response    = null;
    }

    private function rollup(int $ms): void
    {
        $bucket = 'h' . $this->bucketIndex($ms);
        $key    = [
            'app'         => '',
            'environment' => mb_substr((string) app()->environment(), 0, 50),
            'method'      => mb_substr((string) $this->response['method'], 0, 10),
            'route'       => mb_substr((string) $this->response['route'], 0, 255),
            'bucket'      => now()->startOfHour()->toDateTimeString(),
        ];
        $error = $this->response['status'] >= 500 ? 1 : 0;

        // Sampled requests stand for the ones that were not: each counts 1 / rate.
        $weight = max(1, (int) round(1 / max(0.001, $this->rate())));

        $inserted = $this->telescopeQuery('telescope_lens_perf')->insertOrIgnore($key + [
            'count' => $weight, 'errors' => $error * $weight, 'total_ms' => $ms * $weight, 'max_ms' => $ms,
            'queries' => $this->queryCount * $weight, $bucket => $weight,
        ]);

        if ($inserted !== 1) {
            $grammar = $this->telescopeQuery('telescope_lens_perf')->getGrammar();
            $col     = fn (string $c) => $grammar->wrap('telescope_lens_perf.' . $c);

            $this->telescopeQuery('telescope_lens_perf')->where($key)->update([
                'count'    => DB::raw($col('count') . ' + ' . $weight),
                'errors'   => DB::raw($col('errors') . ' + ' . ($error * $weight)),
                'total_ms' => DB::raw($col('total_ms') . ' + ' . ($ms * $weight)),
                'queries'  => DB::raw($col('queries') . ' + ' . ($this->queryCount * $weight)),
                'max_ms'   => DB::raw('CASE WHEN ' . $col('max_ms') . ' < ' . $ms . ' THEN ' . $ms . ' ELSE ' . $col('max_ms') . ' END'),
                $bucket    => DB::raw($col($bucket) . ' + ' . $weight),
            ]);
        }
    }

    private function raiseIssues(int $ms): void
    {
        $route   = (string) $this->response['route'];
        $method  = (string) $this->response['method'];
        $where   = "{$method} {$route}";
        $capture = app(Capturer::class);

        $slowRequest = (int) config('telescope-lens.performance.slow_request_ms', 3000);
        if ($slowRequest > 0 && $ms >= $slowRequest) {
            $capture->captureEvent($this->event('perf.slow_request', "Slow request: {$where} took {$ms} ms", "slow_request\n{$where}", [
                'duration_ms' => $ms, 'threshold_ms' => $slowRequest, 'queries' => $this->queryCount,
                'top_queries' => $this->topQueries(),
            ]));
        }

        foreach ($this->slowQueries as $query) {
            $capture->captureEvent($this->event('perf.slow_query', sprintf('Slow query (%d ms): %s', $query['ms'], mb_substr($query['sql'], 0, 300)),
                "slow_query\n{$query['sql']}", ['duration_ms' => round($query['ms'], 1), 'sql' => $query['sql']], $query['where']));
        }

        $threshold = $this->nPlusOneThreshold();
        foreach ($this->queries as $query) {
            if ($threshold > 0 && $query['count'] >= $threshold && preg_match('/^\s*select\b/i', $query['sql'])) {
                $capture->captureEvent($this->event('perf.n_plus_one', sprintf('N+1 query: ran %d times in %s — %s', $query['count'], $where, mb_substr($query['sql'], 0, 200)),
                    "n_plus_one\n{$where}\n{$query['sql']}", ['times' => $query['count'], 'total_ms' => round($query['ms'], 1), 'sql' => $query['sql']], $query['where']));
            }
        }
    }

    private function event(string $class, string $message, string $key, array $context, ?array $where = null): array
    {
        $event = app(EventBuilder::class)->fromLog('warning', $message, []);

        return array_merge($event, [
            'type'        => 'performance',
            'level'       => 'warning',
            'class'       => $class,
            'message'     => mb_substr($message, 0, 2000),
            'fingerprint' => sha1("performance\n" . $key),
            'context'     => $context,
            'frames'      => $where ? [$where] : [],
            'file'        => $where['file'] ?? null,
            'line'        => $where['line'] ?? null,
        ]);
    }

    /** @return list<array{sql: string, times: int, total_ms: float}> */
    private function topQueries(): array
    {
        $queries = $this->queries;
        uasort($queries, fn ($a, $b) => $b['ms'] <=> $a['ms']);

        return array_map(fn ($q) => ['sql' => mb_substr($q['sql'], 0, 300), 'times' => $q['count'], 'total_ms' => round($q['ms'], 1)], array_values(array_slice($queries, 0, 5)));
    }

    /** The first frame in application code that led to the current query. */
    private function callSite(): ?array
    {
        $fingerprinter = app(IssueFingerprinter::class);
        // This package's own files, wherever it is checked out: not application code, whatever the folder is called.
        $own = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $frame) {
            $file = $frame['file'] ?? null;
            if ($file === null) {
                continue;
            }
            $relative = $fingerprinter->relativePath($file);
            if (! str_starts_with($relative, 'vendor/') && ! str_starts_with($file, $own)) {
                return ['file' => $relative, 'line' => $frame['line'] ?? null, 'in_app' => true, 'symbol' => null];
            }
        }

        return null;
    }

    /** `in (?, ?, ?)` and `in (?, ?)` are the same query. */
    private function normalise(string $sql): string
    {
        $sql = preg_replace('/\(\s*\?(?:\s*,\s*\?)+\s*\)/', '(?…)', $sql) ?? $sql;

        return mb_substr(trim(preg_replace('/\s+/', ' ', $sql) ?? $sql), 0, 1000);
    }

    private function nPlusOneThreshold(): int
    {
        return (int) config('telescope-lens.performance.n_plus_one_threshold', 10);
    }

    private function rate(): float
    {
        return min(1.0, max(0.0, (float) config('telescope-lens.performance.sample_rate', 1.0)));
    }

    private function sampled(): bool
    {
        $rate = $this->rate();

        return $rate >= 1.0 || ($rate > 0 && mt_rand() / mt_getrandmax() < $rate);
    }

    private function bucketIndex(int $ms): int
    {
        foreach (self::BUCKETS as $i => $bound) {
            if ($ms <= $bound) {
                return $i;
            }
        }

        return 15;
    }
}
