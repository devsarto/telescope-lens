<?php

namespace DevSarto\TelescopeLens\Services\Performance;

/**
 * Writes what one request or queued job did to the hourly HTTP and query rollups: per host its
 * outgoing calls, per query pattern its executions. A run writes at most MAX_ROWS of each, its
 * costliest, and an hour holds at most MAX_NEW_PER_HOUR of each, so the cost of a run and the
 * size of the tables stay bounded whatever the application does.
 */
class WorkRollup
{
    public const MAX_ROWS = 10;

    /** Patterns, or hosts, one hour can hold: past it, one not seen yet this hour is not recorded. */
    public const MAX_NEW_PER_HOUR = 2000;

    public function __construct(private readonly HourlyRollup $rollup) {}

    /**
     * @param  array<string, array{sql: string, connection: string, family_hash: string, count: int, ms: float, max: float, h: list<int>, where: ?array}>  $queries
     * @param  array<string, array{calls: int, responses: int, server_errors: int, client_errors: int, connection_errors: int, ms: float, max: float, h: list<int>}>  $hosts
     */
    public function write(array $queries, array $hosts, int $nPlusOne, int $weight): void
    {
        $env    = mb_substr((string) app()->environment(), 0, 50);
        $bucket = now()->startOfHour()->toDateTimeString();

        $patterns = $this->patterns($queries, $nPlusOne);
        uasort($patterns, fn ($a, $b) => $b['ms'] <=> $a['ms']);
        foreach (array_slice($patterns, 0, self::MAX_ROWS, true) as $q) {
            $where = $q['where'] ? mb_substr($q['where']['file'] . ($q['where']['line'] ? ':' . $q['where']['line'] : ''), 0, 255) : null;
            $this->rollup->add('telescope_lens_queries', [
                'app' => '', 'environment' => $env, 'hash' => sha1($q['connection'] . "\0" . $q['sql']), 'bucket' => $bucket,
            ], [
                'executions' => $q['count'] * $weight,
                'runs'       => $weight,
                'n_plus_one' => ($q['n_plus_one'] ? 1 : 0) * $weight,
                // Microseconds: most queries take under a millisecond, and whole ones would add nothing.
                'total_us'   => (int) round($q['ms'] * 1000) * $weight,
            ] + $this->histogram($q['h'], $weight), ['max_ms' => (int) round($q['max'])], [
                'connection' => mb_substr($q['connection'], 0, 50), 'sql' => $q['sql'], 'location' => $where, 'family_hash' => $q['family_hash'],
            ], self::MAX_NEW_PER_HOUR);
        }

        uasort($hosts, fn ($a, $b) => $b['calls'] <=> $a['calls']);
        foreach (array_slice($hosts, 0, self::MAX_ROWS, true) as $host => $h) {
            $this->rollup->add('telescope_lens_http', [
                'app' => '', 'environment' => $env, 'host' => mb_substr($host, 0, 255), 'bucket' => $bucket,
            ], [
                'calls'             => $h['calls'] * $weight,
                'responses'         => $h['responses'] * $weight,
                'server_errors'     => $h['server_errors'] * $weight,
                'client_errors'     => $h['client_errors'] * $weight,
                'connection_errors' => $h['connection_errors'] * $weight,
                'total_ms'          => (int) round($h['ms']) * $weight,
            ] + $this->histogram($h['h'], $weight), ['max_ms' => (int) round($h['max'])], [], self::MAX_NEW_PER_HOUR);
        }
    }

    /**
     * The run's statements under the pattern each is stored as (QueryPattern): statements that
     * differ only in an inline value, or in how many rows they insert, are one pattern. It ran
     * as an N+1 when one of them did, by the rule that raises the N+1 issue.
     *
     * @return array<string, array{sql: string, connection: string, family_hash: string, count: int, ms: float, max: float, h: list<int>, where: ?array, n_plus_one: bool}>
     */
    private function patterns(array $queries, int $nPlusOne): array
    {
        $patterns = [];
        foreach ($queries as $q) {
            $sql = QueryPattern::of($q['sql']);
            $key = $q['connection'] . "\0" . $sql;
            $n1  = PerformanceRecorder::ranAsNPlusOne($q, $nPlusOne);

            if (! isset($patterns[$key])) {
                $patterns[$key] = ['sql' => $sql, 'n_plus_one' => $n1] + $q;

                continue;
            }

            $p = &$patterns[$key];
            $p['count']     += $q['count'];
            $p['ms']        += $q['ms'];
            $p['max']        = max($p['max'], $q['max']);
            $p['where']    ??= $q['where'];
            $p['n_plus_one'] = $p['n_plus_one'] || $n1;
            foreach ($q['h'] as $i => $n) {
                $p['h'][$i] += $n;
            }
            unset($p);
        }

        return $patterns;
    }

    /** @return array<string, int> only the buckets that have counts */
    private function histogram(array $h, int $weight): array
    {
        $out = [];
        foreach ($h as $i => $n) {
            if ($n > 0) {
                $out['h' . $i] = $n * $weight;
            }
        }

        return $out;
    }
}
