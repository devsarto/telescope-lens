<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use DevSarto\TelescopeLens\Support\Timestamp;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/**
 * The requests behind a route's numbers on the Performance tab: the slowest, the latest or
 * the failed ones Telescope still holds, each one a link to its timeline in Explore.
 *
 * Requests are found by the route tag (RouteTag). Telescope keeps what its own filters let
 * through and prunes the rest, so this is a sample of the route's traffic, not all of it.
 */
class RouteRequests
{
    use UsesTelescopeDatabase;

    public const ORDERS = ['slowest', 'recent', 'errors'];

    /** Most recent requests of the route looked at to pick the slowest or failed ones. */
    public const SCAN = 2000;

    /** Rows read at a time while scanning: request rows carry headers and bodies. */
    private const CHUNK = 200;

    /**
     * @return array{requests: list<array>, matched: int, scanned_all: bool}
     */
    public function find(string $method, string $route, int $hours, string $order = 'slowest', int $limit = 20): array
    {
        $order = in_array($order, self::ORDERS, true) ? $order : 'slowest';
        $limit = max(1, min($limit, 100));
        $query = fn () => $this->telescopeQuery()
            ->where('type', 'request')
            ->where('created_at', '>=', now()->subHours(max(1, $hours))->toDateTimeString())
            ->whereIn('uuid', $this->telescopeQuery('telescope_entries_tags')
                ->where('tag', RouteTag::for($method, $route))
                ->select('entry_uuid'));

        // The latest: only the rows shown are read.
        if ($order === 'recent') {
            $rows = $query()->orderByDesc('sequence')->limit($limit)->get(['uuid', 'batch_id', 'content', 'created_at']);

            return [
                'requests'    => $this->withQueryCounts($rows->map(fn ($row) => $this->summary($row))->all()),
                'matched'     => $query()->count(),
                'scanned_all' => true,
            ];
        }

        // The slowest or the failed: the latest SCAN requests are read a chunk at a time,
        // and only their summaries are kept.
        $kept    = [];
        $scanned = 0;
        $scannedAll = true;
        foreach ($query()->select(['sequence', 'uuid', 'batch_id', 'content', 'created_at'])->lazyByIdDesc(self::CHUNK, 'sequence') as $row) {
            if (++$scanned > self::SCAN) {
                $scannedAll = false;
                break;
            }
            $summary = $this->summary($row);
            if ($order === 'errors' && ($summary['status'] ?? 0) < 500) {
                continue;
            }
            $kept[] = $summary;
        }

        if ($order === 'slowest') {
            // Stable, and a request without a duration sorts last, not first.
            usort($kept, fn ($a, $b) => ($b['duration'] ?? -1) <=> ($a['duration'] ?? -1));
        }

        return [
            'requests'    => $this->withQueryCounts(array_slice($kept, 0, $limit)),
            'matched'     => count($kept),
            'scanned_all' => $scannedAll,
        ];
    }

    /** What the list shows of a request; the query string is left out, it carries tokens. */
    private function summary(object $row): array
    {
        $content = json_decode((string) $row->content, true) ?: [];

        return [
            'uuid'       => $row->uuid,
            'batch_id'   => $row->batch_id,
            'created_at' => Timestamp::iso($row->created_at),
            'method'     => $content['method'] ?? null,
            'uri'        => isset($content['uri']) ? (string) strtok((string) $content['uri'], '?') : null,
            'status'     => isset($content['response_status']) ? (int) $content['response_status'] : null,
            'duration'   => isset($content['duration']) ? (float) $content['duration'] : null,
            'memory_mb'  => isset($content['memory']) ? (float) $content['memory'] : null,
            'user_id'    => $content['user']['id'] ?? null,
        ];
    }

    /** How many queries each request ran: the shape of its timeline at a glance. */
    private function withQueryCounts(array $requests): array
    {
        $batches = array_values(array_filter(array_unique(array_column($requests, 'batch_id'))));
        if ($batches === []) {
            return $requests;
        }

        $counts = $this->telescopeQuery()
            ->where('type', 'query')
            ->whereIn('batch_id', $batches)
            ->selectRaw('batch_id, count(*) as n')
            ->groupBy('batch_id')
            ->pluck('n', 'batch_id');

        return array_map(fn ($r) => $r + ['queries' => (int) ($counts[$r['batch_id']] ?? 0)], $requests);
    }
}
