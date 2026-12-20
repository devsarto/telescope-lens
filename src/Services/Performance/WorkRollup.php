<?php

namespace DevSarto\TelescopeLens\Services\Performance;

/**
 * Writes what one request or queued job did to the hourly HTTP and query rollups: per host its
 * outgoing calls, per query pattern its executions. A run writes at most MAX_ROWS of each, its
 * costliest, so its cost stays bounded whatever it did.
 */
class WorkRollup
{
    public const MAX_ROWS = 10;

    public function __construct(private readonly HourlyRollup $rollup) {}

    /**
     * @param  array<string, array{sql: string, connection: string, family_hash: string, count: int, ms: float, max: float, h: list<int>, where: ?array}>  $queries
     * @param  array<string, array{calls: int, responses: int, server_errors: int, client_errors: int, connection_errors: int, ms: float, max: float, h: list<int>}>  $hosts
     */
    public function write(array $queries, array $hosts, int $nPlusOne, int $weight): void
    {
        $env    = mb_substr((string) app()->environment(), 0, 50);
        $bucket = now()->startOfHour()->toDateTimeString();

        uasort($queries, fn ($a, $b) => $b['ms'] <=> $a['ms']);
        foreach (array_slice($queries, 0, self::MAX_ROWS, true) as $q) {
            $where = $q['where'] ? mb_substr($q['where']['file'] . ($q['where']['line'] ? ':' . $q['where']['line'] : ''), 0, 255) : null;
            $this->rollup->add('telescope_lens_queries', [
                'app' => '', 'environment' => $env, 'hash' => sha1($q['connection'] . "\0" . $q['sql']), 'bucket' => $bucket,
            ], [
                'executions' => $q['count'] * $weight,
                'runs'       => $weight,
                'n_plus_one' => ($nPlusOne > 0 && $q['count'] >= $nPlusOne ? 1 : 0) * $weight,
                'total_ms'   => (int) round($q['ms']) * $weight,
            ] + $this->histogram($q['h'], $weight), ['max_ms' => (int) round($q['max'])], [
                'connection' => mb_substr($q['connection'], 0, 50), 'sql' => $q['sql'], 'location' => $where, 'family_hash' => $q['family_hash'],
            ]);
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
            ] + $this->histogram($h['h'], $weight), ['max_ms' => (int) round($h['max'])]);
        }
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
