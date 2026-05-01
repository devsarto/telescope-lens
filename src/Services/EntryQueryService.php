<?php

namespace DevSarto\TelescopeSarto\Services;

use Carbon\Carbon;
use DateTime;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use DevSarto\TelescopeSarto\Traits\UsesTelescopeDatabase;

/**
 * Handles all database queries and filter logic for Telescope entries.
 *
 * Uses the UsesTelescopeDatabase trait for connection management, and delegates
 * all output formatting to EntryFormatterService. Methods in this class return
 * API-ready arrays (via the formatter) so controllers stay thin.
 */
class EntryQueryService
{
    use UsesTelescopeDatabase;

    /** Types that are always secondary — never shown at the top level. */
    public const HIDDEN_ENTRY_TYPES = ['query', 'log', 'gate', 'model', 'cache', 'redis', 'view', 'dump'];

    public function __construct(private EntryFormatterService $formatter) {}

    // ─── Filter building ────────────────────────────────────────────────────────

    /**
     * Parse all supported filter parameters from an HTTP request into a normalized array.
     *
     * Covers type/batch/family filters, cursor pagination, user identity, tags,
     * content-specific fields (status, method, level, slow, etc.), and date ranges.
     */
    public function buildFilters(Request $request): array
    {
        $filters = [];

        foreach (['type', 'batch_id', 'family_hash'] as $param) {
            if ($v = $request->query($param)) {
                $filters[$param] = $v;
            }
        }

        if ($before = $request->query('before_sequence')) {
            $filters['before_sequence'] = (int) $before;
        }

        if ($request->has('index_only')) {
            $filters['index_only'] = $request->query('index_only') !== 'false';
        }

        if ($userId = $request->query('user_id')) {
            $filters['user_id'] = (int) $userId;
        }
        if ($email = $request->query('user_email')) {
            $filters['user_email'] = $email;
        }
        if ($name = $request->query('user_name')) {
            $filters['user_name'] = $name;
        }

        if ($tag = $request->query('tag')) {
            $filters['tag'] = $tag;
        }

        foreach (['status', 'method', 'queue', 'connection', 'ability', 'command'] as $field) {
            if ($v = $request->query($field)) {
                $filters[$field] = $v;
            }
        }

        // log_level param maps to 'level' (the content JSON key)
        if ($v = $request->query('log_level') ?: $request->query('level')) {
            $filters['level'] = $v;
        }
        if ($request->has('slow')) {
            $filters['slow'] = $request->boolean('slow');
        }
        if ($uriContains = $request->query('uri_contains')) {
            $filters['uri_contains'] = $uriContains;
        }
        if ($sqlContains = $request->query('sql_contains')) {
            $filters['sql_contains'] = $sqlContains;
        }
        if ($exClass = $request->query('exception_class')) {
            $filters['exception_class'] = $exClass;
        }

        $filters['date_range'] = $this->getDateTimeFilter($request);

        return $filters;
    }

    /**
     * Resolve a time-range shorthand string (e.g. '1h', '7d') to an absolute datetime string.
     *
     * Returns null for unrecognised values. Used both by getDateTimeFilter() and by
     * the search() controller when merging LLM-derived time hints.
     */
    public function resolveTimeRange(string $timeRange): ?string
    {
        return match ($timeRange) {
            '15m' => now()->subMinutes(15)->toDateTimeString(),
            '1h'  => now()->subHour()->toDateTimeString(),
            '6h'  => now()->subHours(6)->toDateTimeString(),
            '24h' => now()->subDay()->toDateTimeString(),
            '7d'  => now()->subDays(7)->toDateTimeString(),
            '30d' => now()->subDays(30)->toDateTimeString(),
            default => null,
        };
    }

    /**
     * Parse date/time filter params from a request into a ['from' => ..., 'to' => ...] range.
     *
     * Handles both time_range shorthands (15m, 1h, 6h, 24h, 7d, 30d) and explicit
     * date_from / date_to params with optional time_from / time_to companions.
     * Returns null when no date filter is present.
     */
    public function getDateTimeFilter(Request $request): ?array
    {
        if ($timeRange = $request->query('time_range')) {
            $since = $this->resolveTimeRange($timeRange);
            if ($since) {
                return ['from' => $since];
            }
        }

        $result   = [];
        $dateFrom = $request->query('date_from');
        $dateTo   = $request->query('date_to');

        if ($dateFrom) {
            try {
                $result['from'] = Carbon::parse($dateFrom . ' ' . $request->query('time_from', '00:00:00'))->toDateTimeString();
            } catch (\Exception) {
            }
        }
        if ($dateTo) {
            try {
                $result['to'] = Carbon::parse($dateTo . ' ' . $request->query('time_to', '23:59:59'))->toDateTimeString();
            } catch (\Exception) {
            }
        }

        return $result ?: null;
    }

    // ─── Entry fetching ─────────────────────────────────────────────────────────

    /**
     * Fetch the most recent Telescope entries matching the given filters.
     *
     * When no active filter is present, restricts to should_display_on_index=1 entries
     * and excludes HIDDEN_ENTRY_TYPES — mirroring Telescope's own index behaviour.
     * Returns formatted arrays ready for JSON serialisation.
     */
    public function getRecentEntries(array $filters = [], int $limit = 50): array
    {
        $builder = $this->telescopeQuery()->orderBy('sequence', 'desc');
        $builder = $this->applyFiltersToBuilder($builder, $filters);

        $hasActiveFilter = !empty($filters['type'])
            || !empty($filters['tag'])
            || !empty($filters['user_id'])
            || !empty($filters['batch_id'])
            || !empty($filters['family_hash'])
            || !empty($filters['status'])
            || !empty($filters['method'])
            || !empty($filters['level'])
            || !empty($filters['date_range']);

        if (!$hasActiveFilter) {
            $builder->where('should_display_on_index', 1)
                    ->whereNotIn('type', self::HIDDEN_ENTRY_TYPES);
        }

        return $builder->limit($limit)
            ->get()
            ->map(fn ($entry) => $this->formatter->formatEntry($entry))
            ->toArray();
    }

    /**
     * Fetch and format entries by UUID, re-applying filters and sorting by recency.
     *
     * Used after Qdrant vector search returns a UUID list — filters are re-applied at the
     * SQL level so date range, status, method, etc. still work in AI search mode.
     */
    public function fetchEntriesWithDetails(array $uuids, int $limit = 100, array $filters = []): array
    {
        if (empty($uuids)) {
            return [];
        }

        $builder = $this->telescopeQuery()
            ->whereIn('uuid', array_slice($uuids, 0, $limit))
            ->orderBy('created_at', 'desc');

        if (!empty($filters)) {
            $builder = $this->applyFiltersToBuilder($builder, $filters);
        }

        return $builder->get()
            ->map(fn ($entry) => $this->formatter->formatEntry($entry))
            ->toArray();
    }

    /**
     * Hydrate vector search hits stored at batch granularity.
     *
     * Vector point IDs are batch_id values for batched entries and the entry uuid
     * for standalone synthetic batches. This method maps those IDs back to the
     * top-level visible Telescope entry that should represent each hit, while
     * preserving the vector-store ranking order.
     *
     * @param string[] $exclude Entry types to exclude (also dropped at SQL level
     *                          so batch siblings can't smuggle excluded types in).
     */
    public function fetchVectorMatches(array $ids, int $limit = 100, array $filters = [], array $exclude = []): array
    {
        $ids = array_values(array_unique(array_filter(array_slice($ids, 0, $limit))));
        if (empty($ids)) {
            return [];
        }

        $queryFilters = $filters;
        unset($queryFilters['batch_id'], $queryFilters['before_sequence']);

        $explicitHiddenType = !empty($queryFilters['type'])
            && in_array($queryFilters['type'], self::HIDDEN_ENTRY_TYPES, true);

        $builder = $this->telescopeQuery()
            ->where(function ($q) use ($ids) {
                $q->whereIn('batch_id', $ids)
                  ->orWhereIn('uuid', $ids);
            });

        // Only enforce the top-level visibility constraints when the caller
        // hasn't explicitly asked for a hidden type (e.g. semantic search
        // for `type=query`). Otherwise the SQL hydration would always return [].
        if (!$explicitHiddenType) {
            $builder->where('should_display_on_index', 1)
                    ->whereNotIn('type', self::HIDDEN_ENTRY_TYPES);
        }

        $exclude = array_values(array_filter($exclude, 'is_string'));
        if (!empty($exclude)) {
            $builder->whereNotIn('type', $exclude);
        }

        if (!empty($queryFilters)) {
            $builder = $this->applyFiltersToBuilder($builder, $queryFilters);
        }

        $rows = $builder->get();

        $priority = ['request' => 1, 'job' => 2, 'command' => 3, 'schedule' => 4, 'exception' => 5];
        $bestById = [];

        foreach ($rows as $entry) {
            $key = $entry->batch_id ?: $entry->uuid;
            if (!in_array($key, $ids, true)) {
                continue;
            }

            $current = $bestById[$key] ?? null;
            $entryPriority = $priority[$entry->type] ?? 99;
            $currentPriority = $current ? ($priority[$current->type] ?? 99) : PHP_INT_MAX;

            if ($current === null
                || $entryPriority < $currentPriority
                || ($entryPriority === $currentPriority && $entry->sequence < $current->sequence)) {
                $bestById[$key] = $entry;
            }
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($bestById[$id])) {
                $ordered[] = $this->formatter->formatEntry($bestById[$id]);
            }
        }

        return $this->attachBatchStats($ordered);
    }

    /**
     * Fetch one representative (priority: request > job > command > schedule > exception)
     * entry per batch_id in a single query. Preserves the input ordering. Used by
     * searchSimilar to avoid N+1 hydration after vector search.
     *
     * @param string[] $batchIds
     */
    public function fetchPrimariesByBatchIds(array $batchIds): array
    {
        $batchIds = array_values(array_unique(array_filter($batchIds)));
        if (empty($batchIds)) {
            return [];
        }

        $rows = $this->telescopeQuery()
            ->where(function ($q) use ($batchIds) {
                $q->whereIn('batch_id', $batchIds)
                  ->orWhereIn('uuid', $batchIds);
            })
            ->whereNotIn('type', self::HIDDEN_ENTRY_TYPES)
            ->get();

        $priority = ['request' => 1, 'job' => 2, 'command' => 3, 'schedule' => 4, 'exception' => 5];
        $bestById = [];

        foreach ($rows as $entry) {
            $key = $entry->batch_id ?: $entry->uuid;
            if (!in_array($key, $batchIds, true)) {
                continue;
            }

            $current = $bestById[$key] ?? null;
            $entryPriority = $priority[$entry->type] ?? 99;
            $currentPriority = $current ? ($priority[$current->type] ?? 99) : PHP_INT_MAX;

            if ($current === null
                || $entryPriority < $currentPriority
                || ($entryPriority === $currentPriority && $entry->sequence < $current->sequence)) {
                $bestById[$key] = $entry;
            }
        }

        $ordered = [];
        foreach ($batchIds as $id) {
            if (isset($bestById[$id])) {
                $ordered[] = $this->formatter->formatEntry($bestById[$id]);
            }
        }

        return $this->attachBatchStats($ordered);
    }

    /**
     * SQL LIKE fallback search on the content column, excluding hidden entry types.
     *
     * Used when the AI search pipeline fails or when the classic /entries endpoint
     * receives a query string.
     */
    public function fallbackSearch(string $query, array $filters = [], int $limit = 20): array
    {
        $builder = $this->telescopeQuery()
            ->where('content', 'LIKE', "%{$query}%")
            ->whereNotIn('type', self::HIDDEN_ENTRY_TYPES);

        $builder = $this->applyFiltersToBuilder($builder, $filters);

        return $builder->limit($limit)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($entry) => $this->formatter->formatEntry($entry))
            ->toArray();
    }

    /**
     * Return one representative entry per batch, ordered by most recent activity.
     *
     * Priority within a batch: request > job > command > schedule > exception > first seen.
     * Standalone entries (no batch_id) are included as-is.
     *
     * Fetches in 100-row chunks until limit+1 unique batches are found, then computes a
     * precise cursor via MIN(sequence) so next-page pagination stays consistent regardless
     * of how many index entries exist per batch.
     *
     * @return array{0: array, 1: bool}  [formatted entries, hasMore]
     */
    public function getBatchViewRoots(array $filters, int $limit): array
    {
        $typePriority = ['request' => 1, 'job' => 2, 'command' => 3, 'schedule' => 4, 'exception' => 5];

        $batchBest  = [];
        $standalone = [];

        $baseFilters = $filters;
        unset($baseFilters['before_sequence']);
        $cursor    = $filters['before_sequence'] ?? null;

        $chunkSize = 100;
        $maxRows   = 2000;
        $scanned   = 0;
        $hasMore   = false;

        while ($scanned < $maxRows) {
            $iterFilters = array_merge($baseFilters, ['index_only' => true]);
            if ($cursor !== null) {
                $iterFilters['before_sequence'] = $cursor;
            }

            $chunk    = $this->getRecentEntries($iterFilters, $chunkSize);
            $scanned += count($chunk);

            foreach ($chunk as $entry) {
                $bid      = $entry['batch_id'] ?? null;
                $priority = $typePriority[$entry['type']] ?? 99;

                if ($bid === null) {
                    $standalone[] = $entry;
                } elseif (!isset($batchBest[$bid])) {
                    $batchBest[$bid] = $entry;
                } elseif ($priority < ($typePriority[$batchBest[$bid]['type']] ?? 99)) {
                    $batchBest[$bid] = $entry;
                }
            }

            $totalUnique = count($standalone) + count($batchBest);

            if ($totalUnique > $limit) {
                $hasMore = true;
                break;
            }

            if (count($chunk) < $chunkSize) {
                break;
            }

            $last   = end($chunk);
            $cursor = $last['sequence'] ?? null;
            if ($cursor === null) break;
        }

        $result = array_merge($standalone, array_values($batchBest));
        usort($result, fn ($a, $b) => ($b['sequence'] ?? 0) <=> ($a['sequence'] ?? 0));
        $result = array_slice($result, 0, $limit);

        if (!empty($result)) {
            $shownBatchIds = array_values(array_filter(array_column($result, 'batch_id')));
            $minSeq        = null;

            if (!empty($shownBatchIds)) {
                $dbMin  = $this->telescopeQuery()
                    ->selectRaw('MIN(sequence) as min_seq')
                    ->whereIn('batch_id', $shownBatchIds)
                    ->where('should_display_on_index', 1)
                    ->value('min_seq');
                $minSeq = $dbMin !== null ? (int) $dbMin : null;
            }

            foreach ($result as $e) {
                if (($e['batch_id'] ?? null) === null) {
                    $seq = $e['sequence'] ?? null;
                    if ($seq !== null && ($minSeq === null || $seq < $minSeq)) {
                        $minSeq = $seq;
                    }
                }
            }

            if ($minSeq !== null) {
                $result[count($result) - 1]['_batch_cursor'] = $minSeq;
            }
        }

        return [$this->attachBatchStats($result), $hasMore];
    }

    /**
     * Append per-batch non-hidden type counts to each entry that has a batch_id.
     *
     * Batches all batch_ids into a single DB query to avoid N+1. Counts are keyed
     * by type so the frontend can render chips (e.g. "query ×66, event ×3").
     * All types are counted — display filtering is the frontend's responsibility.
     */
    public function attachBatchStats(array $entries): array
    {
        $batchIds = array_values(array_unique(array_filter(array_column($entries, 'batch_id'))));

        if (empty($batchIds)) {
            return $entries;
        }

        $rows = $this->telescopeQuery()
            ->selectRaw('batch_id, type, COUNT(*) as cnt')
            ->whereIn('batch_id', $batchIds)
            ->groupBy('batch_id', 'type')
            ->get();

        $lookup = [];
        foreach ($rows as $row) {
            $lookup[$row->batch_id][$row->type] = (int) $row->cnt;
        }

        return array_map(function (array $entry) use ($lookup) {
            if ($entry['batch_id'] && isset($lookup[$entry['batch_id']])) {
                $entry['batch_stats'] = $lookup[$entry['batch_id']];
            }
            return $entry;
        }, $entries);
    }

    // ─── Composite response builders ────────────────────────────────────────────

    /**
     * Build the complete batch-tree response payload for a given batch_id.
     *
     * Identifies the primary entry (request > job > command > schedule, then
     * should_display_on_index, then first). Groups the remaining entries by type,
     * annotates query entries with duplicate/N+1 counts, and summarises DB performance.
     * Returns null when no entries exist for the batch_id.
     */
    public function buildBatchTree(string $batchId, int $limit): ?array
    {
        $total = $this->telescopeQuery()->where('batch_id', $batchId)->count();

        if ($total === 0) {
            return null;
        }

        $entries = $this->telescopeQuery()
            ->where('batch_id', $batchId)
            ->orderBy('sequence', 'asc')
            ->limit($limit)
            ->get();

        $primaryTypes = ['request', 'job', 'command', 'schedule'];
        $primary      = $entries->first(fn ($e) => in_array($e->type, $primaryTypes))
            ?? $entries->first(fn ($e) => (bool) ($e->should_display_on_index ?? 1))
            ?? $entries->first();

        $hashCounts = [];
        foreach ($entries as $e) {
            if ($e->type === 'query') {
                $c    = json_decode($e->content, true) ?? [];
                $hash = $c['hash'] ?? null;
                if ($hash) {
                    $hashCounts[$hash] = ($hashCounts[$hash] ?? 0) + 1;
                }
            }
        }

        $primaryUuid = $primary->uuid;
        $grouped     = $entries
            ->filter(fn ($e) => $e->uuid !== $primaryUuid)
            ->groupBy('type')
            ->map(fn ($group) => $group->map(fn ($e) => $this->formatter->formatEntryForTree($e, $hashCounts))->values())
            ->toArray();

        $queryEntries = $entries->filter(fn ($e) => $e->type === 'query');
        $totalDbMs    = 0;
        $slowCount    = 0;
        foreach ($queryEntries as $e) {
            $c = json_decode($e->content, true) ?? [];
            $totalDbMs += (float) ($c['time'] ?? 0);
            if (!empty($c['slow'])) $slowCount++;
        }

        return [
            'batch_id'      => $batchId,
            'total'         => $total,
            'truncated'     => $total > $limit,
            'limit'         => $limit,
            'primary'       => $this->formatter->formatEntryWithSequence($primary),
            'grouped'       => $grouped,
            'query_summary' => [
                'total_queries'    => $queryEntries->count(),
                'total_db_ms'      => round($totalDbMs, 2),
                'slow_count'       => $slowCount,
                'duplicate_groups' => count(array_filter($hashCounts, fn ($n) => $n >= 2)),
                'n_plus_one'       => count(array_filter($hashCounts, fn ($n) => $n >= 3)),
            ],
        ];
    }

    /**
     * Build the complete timeline (sequence) response payload for a given batch_id.
     *
     * Entries are returned in ASC sequence order. Each entry is annotated with delta_ms
     * from the first event, its own execution duration, the originating file:line, and
     * duplicate/N+1 query flags. Includes primary_uuid (request/job/command/schedule/exception)
     * and a performance summary. Returns null when no entries exist for the batch.
     */
    public function buildSequence(string $batchId, int $limit): ?array
    {
        $total = $this->telescopeQuery()->where('batch_id', $batchId)->count();

        if ($total === 0) {
            return null;
        }

        $entries = $this->telescopeQuery()
            ->where('batch_id', $batchId)
            ->orderBy('sequence', 'asc')
            ->limit($limit)
            ->get();

        // Sub-second delta via DateTime (falls back to 0 if DB stores only second precision)
        $parseTs = fn ($ts) => DateTime::createFromFormat('Y-m-d H:i:s.u', (string) $ts)
            ?: DateTime::createFromFormat('Y-m-d H:i:s', (string) $ts)
            ?: new DateTime((string) $ts);

        $firstUs = (float) $parseTs($entries->first()->created_at)->format('U.u');
        $lastUs  = (float) $parseTs($entries->last()->created_at)->format('U.u');

        // Query hash frequency for duplicate/N+1 detection
        $hashCounts = [];
        foreach ($entries as $e) {
            if ($e->type === 'query') {
                $c = json_decode($e->content, true) ?? [];
                if ($hash = $c['hash'] ?? null) {
                    $hashCounts[$hash] = ($hashCounts[$hash] ?? 0) + 1;
                }
            }
        }

        // Identify the primary entry by type priority — request is always the outermost
        // trigger even if its sequence is higher than exception (which is recorded mid-request).
        $primaryTypes = ['request', 'job', 'command', 'schedule', 'exception'];
        $primary = $entries
            ->filter(fn ($e) => in_array($e->type, $primaryTypes))
            ->sortBy(fn ($e) => array_search($e->type, $primaryTypes))
            ->first() ?? $entries->first();
        $primaryUuid  = $primary?->uuid;

        $formatted = $entries->map(function ($entry) use ($firstUs, $hashCounts, $parseTs) {
            $entryUs = (float) $parseTs($entry->created_at)->format('U.u');
            $deltaMs = max(0, round(($entryUs - $firstUs) * 1000, 1));
            $content = json_decode($entry->content, true) ?? [];

            $extra = [
                'delta_ms'        => $deltaMs,
                'duration_own_ms' => $this->formatter->extractOwnDuration($entry->type, $content),
                'origin'          => $this->formatter->extractOrigin($entry, $content),
                'is_slow'         => !empty($content['slow']),
                // Memory usage in KB (Telescope stores MB; multiply × 1024)
                'memory_kb'       => isset($content['memory'])
                    ? (int) round((float) $content['memory'] * 1024)
                    : null,
                // Traceparent for OpenTelemetry correlation (W3C trace-context header)
                'traceparent'     => $content['traceparent'] ?? $content['trace_id'] ?? null,
            ];

            // Queue wait time: delta between job dispatch time and start of this batch
            if ($entry->type === 'job' && isset($content['queued_at'])) {
                try {
                    $queuedUs = (float) $parseTs($content['queued_at'])->format('U.u');
                    $firstBatchUs = $firstUs; // use batch start as proxy for job start
                    $extra['queue_wait_ms'] = max(0, round(($firstBatchUs - $queuedUs) * 1000, 1));
                } catch (\Throwable) {
                    $extra['queue_wait_ms'] = null;
                }
            }

            if ($entry->type === 'query') {
                $hash  = $content['hash'] ?? null;
                $count = $hash ? ($hashCounts[$hash] ?? 1) : 1;
                $extra['duplicate_count'] = $count;
                $extra['is_n_plus_one']   = $count >= 3;
            }

            return array_merge($this->formatter->formatEntryWithSequence($entry, true), $extra);
        })->values()->toArray();

        $totalDbMs = 0;
        $slowCount = 0;
        $peakMemoryKb = 0;
        $typeCounts = [];
        foreach ($entries as $e) {
            $c = json_decode($e->content, true) ?? [];
            $typeCounts[$e->type] = ($typeCounts[$e->type] ?? 0) + 1;
            if ($e->type === 'query') {
                $totalDbMs += (float) ($c['time'] ?? 0);
                if (!empty($c['slow'])) $slowCount++;
            }
            if (isset($c['memory'])) {
                $kb = (int) round((float) $c['memory'] * 1024);
                if ($kb > $peakMemoryKb) $peakMemoryKb = $kb;
            }
        }

        return [
            'batch_id'    => $batchId,
            'total'       => $total,
            'truncated'   => $total > $limit,
            'limit'       => $limit,
            'primary_uuid' => $primaryUuid,
            'duration_ms' => max(0, round(($lastUs - $firstUs) * 1000, 1)),
            'entries'     => $formatted,
            'summary'     => [
                'total_queries'    => $entries->where('type', 'query')->count(),
                'total_db_ms'      => round($totalDbMs, 2),
                'slow_count'       => $slowCount,
                'duplicate_groups' => count(array_filter($hashCounts, fn ($n) => $n >= 2)),
                'n_plus_one'       => count(array_filter($hashCounts, fn ($n) => $n >= 3)),
                'peak_memory_kb'   => $peakMemoryKb ?: null,
                'type_counts'      => $typeCounts,
            ],
        ];
    }

    // ─── Query builder helpers ───────────────────────────────────────────────────

    /**
     * Apply the normalized filter array to a query builder.
     *
     * Handles column equality filters, cursor pagination, should_display_on_index,
     * tag and user_id subquery existence checks, JSON path filters (MySQL native or
     * LIKE fallback), and created_at date range bounds.
     */
    public function applyFiltersToBuilder(Builder $builder, array $filters): Builder
    {
        foreach (['type', 'batch_id', 'family_hash'] as $column) {
            if (!empty($filters[$column])) {
                $builder->where($column, $filters[$column]);
            }
        }

        if (!empty($filters['before_sequence'])) {
            $builder->where('sequence', '<', $filters['before_sequence']);
        }

        if (isset($filters['index_only'])) {
            $builder->where('should_display_on_index', $filters['index_only'] ? 1 : 0);
        }

        if (!empty($filters['tag'])) {
            $builder->whereExists(function ($q) use ($filters) {
                $q->from('telescope_entries_tags')
                    ->whereColumn('telescope_entries_tags.entry_uuid', 'telescope_entries.uuid')
                    ->where('telescope_entries_tags.tag', $filters['tag']);
            });
        }

        if (!empty($filters['user_id'])) {
            $builder->whereExists(function ($q) use ($filters) {
                $q->from('telescope_entries_tags')
                    ->whereColumn('telescope_entries_tags.entry_uuid', 'telescope_entries.uuid')
                    ->where('telescope_entries_tags.tag', 'Auth:' . $filters['user_id']);
            });
        }

        $driver = config('database.connections.' . $this->getTelescopeConnection() . '.driver', 'mysql');

        if (!empty($filters['user_email'])) {
            $this->applyJsonFilter($builder, $driver, 'user.email', $filters['user_email']);
        }
        if (!empty($filters['user_name'])) {
            $this->applyJsonLikeFilter($builder, $driver, 'user.name', $filters['user_name']);
        }
        if (!empty($filters['status'])) {
            $this->applyStatusFilter($builder, $driver, (string) $filters['status']);
        }
        if (!empty($filters['method'])) {
            $this->applyJsonFilter($builder, $driver, 'method', strtoupper($filters['method']));
        }
        if (!empty($filters['level'])) {
            $this->applyJsonFilter($builder, $driver, 'level', $filters['level']);
        }
        if (isset($filters['slow'])) {
            $this->applyJsonFilter($builder, $driver, 'slow', $filters['slow'] ? 1 : 0);
        }
        if (!empty($filters['queue'])) {
            $this->applyJsonFilter($builder, $driver, 'queue', $filters['queue']);
        }
        if (!empty($filters['connection'])) {
            $this->applyJsonFilter($builder, $driver, 'connection', $filters['connection']);
        }
        if (!empty($filters['ability'])) {
            $this->applyJsonFilter($builder, $driver, 'ability', $filters['ability']);
        }
        if (!empty($filters['exception_class'])) {
            $this->applyJsonFilter($builder, $driver, 'class', $filters['exception_class']);
        }
        if (!empty($filters['uri_contains'])) {
            $this->applyJsonLikeFilter($builder, $driver, 'uri', $filters['uri_contains']);
        }
        if (!empty($filters['sql_contains'])) {
            $this->applyJsonLikeFilter($builder, $driver, 'sql', $filters['sql_contains']);
        }
        if (!empty($filters['command'])) {
            $this->applyJsonFilter($builder, $driver, 'command', $filters['command']);
        }

        if (!empty($filters['date_range'])) {
            $range = $filters['date_range'];
            if (!empty($range['from'])) {
                $builder->where('created_at', '>=', $range['from']);
            }
            if (!empty($range['to'])) {
                $builder->where('created_at', '<=', $range['to']);
            }
        }

        return $builder;
    }

    /**
     * Apply an exact-match JSON path filter using JSON_EXTRACT on MySQL,
     * native JSON path operators on Postgres, json_extract() on SQLite, and a
     * key-scoped LIKE for any other driver.
     */
    public function applyJsonFilter(Builder $builder, string $driver, string $path, mixed $value): void
    {
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $builder->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(content, '$.{$path}')) = ?", [$value]);
            return;
        }

        if ($driver === 'pgsql') {
            $builder->whereRaw("(content::jsonb #>> ?) = ?", [$this->jsonPathArray($path), (string) $value]);
            return;
        }

        if ($driver === 'sqlite') {
            $builder->whereRaw("json_extract(content, '$.{$path}') = ?", [$value]);
            return;
        }

        // Generic fallback — scope LIKE to the JSON key so we don't match unrelated content
        $builder->where(function ($q) use ($path, $value) {
            $q->where('content', 'LIKE', "%\"{$path}\":\"{$value}\"%")
              ->orWhere('content', 'LIKE', "%\"{$path}\":{$value}%");
        });
    }

    /**
     * Apply a partial-match JSON path filter. Same driver matrix as applyJsonFilter,
     * but using LIKE semantics. The previous implementation collapsed the non-MySQL
     * branch to a content-wide LIKE, producing false positives across unrelated
     * JSON keys — fixed here by always anchoring the match to the requested path.
     */
    public function applyJsonLikeFilter(Builder $builder, string $driver, string $path, string $value): void
    {
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $builder->whereRaw("JSON_EXTRACT(content, '$.{$path}') LIKE ?", ["%{$value}%"]);
            return;
        }

        if ($driver === 'pgsql') {
            $builder->whereRaw("(content::jsonb #>> ?) ILIKE ?", [$this->jsonPathArray($path), "%{$value}%"]);
            return;
        }

        if ($driver === 'sqlite') {
            $builder->whereRaw("json_extract(content, '$.{$path}') LIKE ?", ["%{$value}%"]);
            return;
        }

        $builder->where('content', 'LIKE', "%\"{$path}\":\"%{$value}%\"%");
    }

    /**
     * Convert a dotted JSON path (e.g. "user.email") to the Postgres array
     * literal form (`{user,email}`) used by the `#>>` operator.
     */
    private function jsonPathArray(string $path): string
    {
        $parts = array_map(fn ($p) => str_replace([',', '{', '}'], '', $p), explode('.', $path));
        return '{' . implode(',', $parts) . '}';
    }

    /**
     * Status exists as response_status on request entries and status on job entries.
     */
    public function applyStatusFilter(Builder $builder, string $driver, string $value): void
    {
        $builder->where(function ($q) use ($driver, $value) {
            $this->applyJsonFilter($q, $driver, 'response_status', $value);
            $q->orWhere(function ($q2) use ($driver, $value) {
                $this->applyJsonFilter($q2, $driver, 'status', $value);
            });
        });
    }

    /**
     * Map the normalized filter array to Qdrant payload filter fields.
     *
     * Only fields that Qdrant indexes (type, batch_id, family_hash) are included.
     */
    public function filtersToQdrant(array $filters): array
    {
        $qdrant = [];
        if (!empty($filters['type'])) {
            $qdrant['type'] = $filters['type'];
        }
        if (!empty($filters['batch_id'])) {
            $qdrant['batch_id'] = $filters['batch_id'];
        }
        if (!empty($filters['family_hash'])) {
            $qdrant['family_hash'] = $filters['family_hash'];
        }
        return $qdrant;
    }
}
