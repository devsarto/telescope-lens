<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use DevSarto\TelescopeLens\Services\Issues\Capture\Capturer;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventBuilder;
use DevSarto\TelescopeLens\Services\Issues\IssueFingerprinter;
// Imported by full name, though they share this namespace: a test runs a copy of this file from another.
use DevSarto\TelescopeLens\Services\Performance\HourlyRollup;
use DevSarto\TelescopeLens\Services\Performance\WorkRollup;
use DevSarto\TelescopeLens\TelescopeLens;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Str;
use Laravel\Telescope\Telescope;

/**
 * Times each web request and watches its queries and outgoing HTTP calls, in memory, then at
 * the end:
 *
 *   • adds the request to its route's hourly rollup (count, errors, time histogram);
 *   • adds its costliest query patterns and its HTTP calls per host to their rollups (as a
 *     queued job does at its end, see flushWork());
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

    /** @var array<string, array{sql: string, connection: string, family_hash: string, count: int, ms: float, max: float, h: list<int>, where: ?array}> */
    private array $queries = [];

    /** @var array<string, array{calls: int, responses: int, server_errors: int, client_errors: int, connection_errors: int, ms: float, max: float, h: list<int>}> */
    private array $hosts = [];

    private int $queryCount = 0;

    /** @var list<array{sql: string, ms: float, where: ?array}> */
    private array $slowQueries = [];

    private ?array $response = null;

    /** Matches the queue's own tables while a worker's job runs (jobStarted()): statements on them are the worker's, not the job's. */
    private ?string $queueStatements = null;

    /**
     * Lens's own outgoing calls (alert deliveries, tickets, embeddings, events sent to a monitor)
     * are not the application's traffic.
     */
    private static int $paused = 0;

    /**
     * Runs Lens's own work without counting its outgoing calls, and without Telescope recording
     * them: a webhook's URL and a routing key are secrets.
     */
    public static function outside(\Closure $work): mixed
    {
        self::$paused++;
        try {
            return class_exists(Telescope::class) ? Telescope::withoutRecording($work) : $work();
        } finally {
            self::$paused--;
        }
    }

    /** Whether Lens's own work is running now (HostTag leaves its calls untagged, as they are uncounted). */
    public static function paused(): bool
    {
        return self::$paused > 0;
    }

    public static function enabled(): bool
    {
        return (bool) config('telescope-lens.performance.enabled', false);
    }


    public function query(string $sql, float $ms, ?string $connection = null): void
    {
        if (str_contains($sql, 'telescope_')) {
            return;   // Telescope's and the package's own work
        }
        if ($this->queueStatements !== null && preg_match($this->queueStatements, $sql) === 1) {
            return;   // the worker deleting, releasing or failing the job it is running, or counting its batch
        }

        $this->queryCount++;
        $key = $this->normalise($sql);

        if (! isset($this->queries[$key])) {
            if (count($this->queries) >= 500) {
                return;
            }
            $this->queries[$key] = ['sql' => $key, 'connection' => (string) $connection, 'family_hash' => md5($sql), 'count' => 0, 'ms' => 0.0, 'max' => 0.0, 'h' => array_fill(0, 16, 0), 'where' => null];
        }

        $entry = &$this->queries[$key];
        $entry['count']++;
        $entry['ms'] += $ms;
        $entry['max'] = max($entry['max'], $ms);
        $entry['h'][HourlyRollup::bucket((int) round($ms))]++;

        // The call site is looked up once per pattern, for the first patterns of a run (shown on
        // Queries) or when it first looks like N+1: a backtrace per query would cost more than it.
        if ($entry['where'] === null && ($entry['count'] === 1 ? count($this->queries) <= 50 : $entry['count'] === $this->nPlusOneThreshold())) {
            $entry['where'] = $this->callSite();
        }

        $slow = (int) config('telescope-lens.performance.slow_query_ms', 1000);
        if ($slow > 0 && $ms >= $slow && count($this->slowQueries) < 5) {
            $this->slowQueries[] = ['sql' => $key, 'ms' => $ms, 'where' => $this->callSite()];
        }
    }

    /**
     * An outgoing HTTP call: its status, or null when no response came (connection refused,
     * timed out); its time when the client measured it.
     */
    public function http(string $host, ?int $status, ?float $ms): void
    {
        if (self::$paused > 0) {
            return;
        }
        if (! isset($this->hosts[$host])) {
            if (count($this->hosts) >= 100) {
                return;
            }
            $this->hosts[$host] = ['calls' => 0, 'responses' => 0, 'server_errors' => 0, 'client_errors' => 0, 'connection_errors' => 0, 'ms' => 0.0, 'max' => 0.0, 'h' => array_fill(0, 16, 0)];
        }

        $entry = &$this->hosts[$host];
        $entry['calls']++;
        if ($status === null) {
            $entry['connection_errors']++;

            return;
        }
        $entry['responses']++;
        $entry['server_errors'] += $status >= 500 ? 1 : 0;
        $entry['client_errors'] += $status >= 400 && $status < 500 ? 1 : 0;
        if ($ms !== null) {
            $entry['ms'] += $ms;
            $entry['max'] = max($entry['max'], $ms);
            $entry['h'][HourlyRollup::bucket((int) round($ms))]++;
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
                $this->rollupWork();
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

    /**
     * Start of a queued job's attempt in a worker: a clean slate, so memory stays flat. Inside
     * the attempt the worker runs statements of its own: on the queue's table when the queue is
     * a `database` one (the job is deleted or released), on the failed-jobs table and on the
     * job-batches table. Those are not the job's work, and are left out.
     */
    public function jobStarted(string $connection): void
    {
        $this->reset();

        $tables = array_filter([
            config("queue.connections.{$connection}.driver") === 'database' ? config("queue.connections.{$connection}.table", 'jobs') : null,
            config('queue.failed.table', 'failed_jobs'),
            config('queue.batching.table', 'job_batches'),
        ], fn ($table) => is_string($table) && $table !== '');

        $this->queueStatements = '/\b(?:' . implode('|', array_map(fn (string $table) => preg_quote($table, '/'), $tables)) . ')\b/';
    }

    /** End of a queued job's attempt: its queries and HTTP calls, as for a request. Never throws. */
    public function flushWork(): void
    {
        try {
            if (TelescopeLens::mode() !== 'agent' && ($this->queries || $this->hosts) && $this->sampled()) {
                $this->rollupWork();
            }
        } catch (\Throwable) {
        }

        $this->reset();
    }

    public function reset(): void
    {
        $this->startedAt   = null;
        $this->queries     = [];
        $this->hosts       = [];
        $this->queryCount  = 0;
        $this->slowQueries = [];
        $this->response    = null;
        $this->queueStatements = null;
    }

    /**
     * Whether one run executed a query often enough to be an N+1: a SELECT, at least
     * `n_plus_one_threshold` times. One rule for the issue raised and for the Queries page.
     *
     * @param  array{sql: string, count: int}  $query
     */
    public static function ranAsNPlusOne(array $query, int $threshold): bool
    {
        return $threshold > 0 && $query['count'] >= $threshold && preg_match('/^\s*select\b/i', $query['sql']) === 1;
    }

    private function rollup(int $ms): void
    {
        $weight = $this->weight();
        $error  = $this->response['status'] >= 500 ? 1 : 0;

        app(HourlyRollup::class)->add('telescope_lens_perf', [
            'app'         => '',
            'environment' => mb_substr((string) app()->environment(), 0, 50),
            'method'      => mb_substr((string) $this->response['method'], 0, 10),
            'route'       => mb_substr((string) $this->response['route'], 0, 255),
            'bucket'      => now()->startOfHour()->toDateTimeString(),
        ], [
            'count'                         => $weight,
            'errors'                        => $error * $weight,
            'total_ms'                      => $ms * $weight,
            'queries'                       => $this->queryCount * $weight,
            'h' . HourlyRollup::bucket($ms) => $weight,
        ], ['max_ms' => $ms]);
    }

    private function rollupWork(): void
    {
        app(WorkRollup::class)->write($this->queries, $this->hosts, $this->nPlusOneThreshold(), $this->weight());
    }

    /** Sampled runs stand for the ones that were not: each counts 1 / rate. */
    private function weight(): int
    {
        return max(1, (int) round(1 / max(0.001, $this->rate())));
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
            if (self::ranAsNPlusOne($query, $threshold)) {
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
}
