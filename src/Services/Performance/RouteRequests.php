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

    /**
     * @return array{requests: list<array>, matched: int, scanned_all: bool}
     */
    public function find(string $method, string $route, int $hours, string $order = 'slowest', int $limit = 20): array
    {
        $order = in_array($order, self::ORDERS, true) ? $order : 'slowest';
        $limit = max(1, min($limit, 100));

        $rows = $this->telescopeQuery()
            ->where('type', 'request')
            ->where('created_at', '>=', now()->subHours(max(1, $hours))->toDateTimeString())
            ->whereIn('uuid', $this->telescopeQuery('telescope_entries_tags')
                ->where('tag', RouteTag::for($method, $route))
                ->select('entry_uuid'))
            ->orderByDesc('sequence')
            ->limit(self::SCAN + 1)
            ->get(['uuid', 'batch_id', 'content', 'created_at']);

        $scannedAll = $rows->count() <= self::SCAN;

        $requests = $rows->take(self::SCAN)->map(function ($row) {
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
        });

        if ($order === 'errors') {
            $requests = $requests->filter(fn ($r) => ($r['status'] ?? 0) >= 500);
        }
        $matched = $requests->count();

        if ($order === 'slowest') {
            // A request without a duration sorts last, not first.
            $requests = $requests->sortByDesc(fn ($r) => $r['duration'] ?? -1);
        }

        $requests = $requests->take($limit)->values()->all();

        return [
            'requests'    => $this->withQueryCounts($requests),
            'matched'     => $matched,
            'scanned_all' => $scannedAll,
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
