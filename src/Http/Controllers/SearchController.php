<?php

namespace DevSarto\TelescopeSarto\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use DevSarto\TelescopeSarto\Services\BatchExpander;
use DevSarto\TelescopeSarto\Services\Embedder;
use DevSarto\TelescopeSarto\Services\EntryFormatterService;
use DevSarto\TelescopeSarto\Services\EntryQueryService;
use DevSarto\TelescopeSarto\Services\QdrantService;
use DevSarto\TelescopeSarto\Services\QueryProcessorService;
use DevSarto\TelescopeSarto\Traits\UsesTelescopeDatabase;

class SearchController extends Controller
{
    use UsesTelescopeDatabase;

    public function __construct(
        private EntryQueryService $queryService,
        private EntryFormatterService $formatterService,
    ) {}

    /**
     * AI-powered semantic search endpoint.
     *
     * Rate-limited per user/IP. When a query is provided, the LLM processes it into intent
     * (cleaned query + hard filters + time hint), which is vectorised and searched via Qdrant.
     * Results are optionally expanded to full batch lifecycles. Falls back to SQL LIKE on
     * any pipeline error. Returns recent entries when no query is given.
     */
    public function search(
        Request $request,
        Embedder $embedder,
        QdrantService $qdrant,
        QueryProcessorService $processor,
        BatchExpander $expander
    ): JsonResponse {
        $userId = $request->user()?->id ?? 'guest';
        $key = 'telescope-sarto:search:' . $userId . ':' . $request->ip();
        $maxAttempts = config('telescope-sarto.rate_limit.search', 100);
        if (!RateLimiter::attempt($key, $maxAttempts, fn () => true, 60)) {
            return response()->json(['error' => 'Rate limit exceeded'], 429);
        }

        $rawQuery = $request->query('q');
        $limit    = min($request->query('limit', 50), 100);
        $filters  = $this->queryService->buildFilters($request);

        if (!$rawQuery) {
            $entries = $this->queryService->getRecentEntries($filters, $limit);
            return response()->json([
                'entries' => $entries,
                'total'   => count($entries),
                'type'    => 'recent',
            ]);
        }

        try {
            // LLM query processing: parse intent → cleaned_query + hard filters
            $intent = $processor->process($rawQuery);

            // Merge LLM-derived filters with explicit request filters (request params win)
            $mergedFilters = array_merge($intent['filters'], array_filter($filters));
            if ($intent['time_hint'] && empty($mergedFilters['date_range'])) {
                $mergedFilters['date_range'] = ['from' => $this->queryService->resolveTimeRange($intent['time_hint'])];
            }

            $vector        = $embedder->embed($intent['cleaned_query']);
            $indexOnly     = $request->query('index_only', 'true') === 'true';
            $qdrantFilters = $this->queryService->filtersToQdrant($mergedFilters);
            $qdrantExclude = is_array($intent['exclude']) ? $intent['exclude'] : [];

            $uuids = $indexOnly
                ? $qdrant->searchIndexableEntries($vector, $qdrantFilters, $qdrantExclude)
                : $qdrant->search($vector, $qdrantFilters, $qdrantExclude);

            // Expand to full request lifecycle via batch siblings
            if (!empty($uuids) && config('telescope-sarto.batch_expansion.enabled', true)) {
                $uuids = $expander->expand(
                    $uuids,
                    config('telescope-sarto.batch_expansion.max_siblings', 50)
                );
            }

            $entries = $uuids ? $this->queryService->fetchEntriesWithDetails($uuids, $limit, $mergedFilters) : [];

            return response()->json([
                'entries'         => $entries,
                'total'           => count($entries),
                'type'            => 'ai_search',
                'query'           => $rawQuery,
                'processed_query' => $intent['cleaned_query'],
                'filters_applied' => $intent['filters'],
            ]);
        } catch (\Throwable $e) {
            $entries = $this->queryService->fallbackSearch($rawQuery, $filters, $limit);
            return response()->json([
                'entries' => $entries,
                'total'   => count($entries),
                'type'    => 'fallback_search',
                'query'   => $rawQuery,
            ]);
        }
    }

    /**
     * Classic (non-AI) entry listing endpoint with filtering and cursor pagination.
     *
     * When a query string is present, performs SQL LIKE search on the content column.
     * Otherwise serves batch-view roots (index_only mode, one entry per batch) or a
     * flat recent-entries list. Fetches limit+1 to determine hasMore without a COUNT query.
     */
    public function entries(Request $request): JsonResponse
    {
        $limit    = min($request->query('limit', 50), 100);
        $filters  = $this->queryService->buildFilters($request);
        $rawQuery = $request->query('q');

        // Classic (non-AI) text search: apply q as a SQL LIKE filter
        if ($rawQuery) {
            $entries = $this->queryService->fallbackSearch($rawQuery, $filters, $limit);
            return response()->json([
                'entries'         => $entries,
                'total'           => count($entries),
                'has_more'        => false,
                'type'            => 'classic_search',
                'query'           => $rawQuery,
                'filters_applied' => array_filter($filters),
            ]);
        }

        // Batch view: one representative entry per batch (works with or without type filter)
        if (!empty($filters['index_only'])) {
            [$entries, $hasMore] = $this->queryService->getBatchViewRoots($filters, $limit);
        } else {
            // Fetch limit+1 to know if there's a next page without an extra COUNT query
            $entries = $this->queryService->getRecentEntries($filters, $limit + 1);
            $hasMore = count($entries) > $limit;
            if ($hasMore) {
                array_pop($entries);
            }
        }

        return response()->json([
            'entries'         => $entries,
            'total'           => count($entries),
            'has_more'        => $hasMore,
            'type'            => 'recent',
            'filters_applied' => array_filter($filters),
        ]);
    }

    /**
     * Return a single entry with its related batch and family entries.
     *
     * Useful for external integrations and deep-linking to a specific Telescope event.
     * Includes all siblings sharing the same batch_id or family_hash.
     */
    public function show(string $uuid): JsonResponse
    {
        $entry = $this->telescopeQuery()->where('uuid', $uuid)->first();

        if (!$entry) {
            return response()->json(['error' => 'Entry not found'], 404);
        }

        $relatedByBatch = $relatedByFamily = [];

        if ($entry->batch_id) {
            $relatedByBatch = $this->telescopeQuery()
                ->where('batch_id', $entry->batch_id)
                ->where('uuid', '!=', $uuid)
                ->orderBy('created_at')
                ->get(['uuid', 'type', 'created_at'])
                ->toArray();
        }

        if (!empty($entry->family_hash)) {
            $relatedByFamily = $this->telescopeQuery()
                ->where('family_hash', $entry->family_hash)
                ->where('uuid', '!=', $uuid)
                ->orderBy('created_at')
                ->get(['uuid', 'type', 'batch_id', 'created_at'])
                ->toArray();
        }

        return response()->json([
            'entry'   => $this->formatterService->formatEntry($entry),
            'related' => [
                'same_batch'  => $relatedByBatch,
                'same_family' => $relatedByFamily,
            ],
        ]);
    }

    /**
     * Return Qdrant-indexed entries sharing a family_hash (recurring endpoint patterns).
     *
     * Intended for future AI semantic search — surfaces all historical occurrences of the
     * same logical request family across different batches.
     */
    public function searchByFamily(Request $request, QdrantService $qdrant): JsonResponse
    {
        $familyHash = $request->query('family_hash');
        if (!$familyHash) {
            return response()->json(['error' => 'Missing family_hash'], 400);
        }

        try {
            $uuids   = $qdrant->searchByFamilyHash($familyHash);
            $entries = $this->queryService->fetchEntriesWithDetails($uuids);
            return response()->json(['entries' => $entries, 'total' => count($entries), 'family_hash' => $familyHash]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Return Qdrant-indexed entries belonging to a batch_id.
     *
     * Intended for future AI semantic search — retrieves all vector-indexed siblings of
     * a batch to enable cross-batch comparison and anomaly detection.
     */
    public function searchByBatch(Request $request, QdrantService $qdrant): JsonResponse
    {
        $batchId = $request->query('batch_id');
        if (!$batchId) {
            return response()->json(['error' => 'Missing batch_id'], 400);
        }

        try {
            $uuids   = $qdrant->searchByBatchId($batchId);
            $entries = $this->queryService->fetchEntriesWithDetails($uuids);
            return response()->json(['entries' => $entries, 'total' => count($entries), 'batch_id' => $batchId]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Return a structured tree view of all entries in a batch, grouped by type.
     *
     * Identifies the primary entry (request > job > command > schedule > should_display_on_index).
     * Annotates query entries with duplicate/N+1 counts. Includes a DB performance summary.
     */
    public function batchTree(Request $request): JsonResponse
    {
        $batchId = $request->query('batch_id');
        if (!$batchId) {
            return response()->json(['error' => 'Missing batch_id'], 400);
        }

        $limit  = min((int) $request->query('limit', 200), 500);
        $result = $this->queryService->buildBatchTree($batchId, $limit);

        if ($result === null) {
            return response()->json(['error' => 'Batch not found'], 404);
        }

        return response()->json($result);
    }

    /**
     * Return all entries in a batch as a flat timeline ordered by sequence ASC.
     *
     * Each entry is annotated with delta_ms from the first event, its own execution
     * duration, originating file:line, and duplicate/N+1 query flags. Includes
     * primary_uuid (the main request/job/command/schedule/exception) and a performance
     * summary.
     */
    public function sequence(Request $request): JsonResponse
    {
        $batchId = $request->query('batch_id');
        if (!$batchId) {
            return response()->json(['error' => 'Missing batch_id'], 400);
        }

        $limit  = min((int) $request->query('limit', 200), 500);
        $result = $this->queryService->buildSequence($batchId, $limit);

        if ($result === null) {
            return response()->json(['entries' => [], 'total' => 0, 'duration_ms' => 0]);
        }

        return response()->json($result);
    }

    /**
     * Return all non-hidden entry types with their counts, ordered by frequency.
     */
    public function types(): JsonResponse
    {
        $types = $this->telescopeQuery()
            ->select('type')
            ->selectRaw('COUNT(*) as count')
            ->whereNotIn('type', EntryQueryService::HIDDEN_ENTRY_TYPES)
            ->groupBy('type')
            ->orderByDesc('count')
            ->get()
            ->toArray();

        return response()->json(['types' => $types]);
    }

    /**
     * Return tag counts from telescope_entries_tags, optionally filtered by a search string.
     */
    public function tags(Request $request): JsonResponse
    {
        $q     = $request->query('q', '');
        $query = DB::connection($this->getTelescopeConnection())
            ->table('telescope_entries_tags');

        if ($q !== '') {
            $query->where('tag', 'LIKE', "%{$q}%");
        }

        $tags = $query->select('tag')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('tag')
            ->orderByDesc('count')
            ->limit(50)
            ->get()
            ->toArray();

        return response()->json(['tags' => $tags]);
    }
}
