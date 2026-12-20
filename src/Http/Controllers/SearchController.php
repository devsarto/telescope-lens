<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use DevSarto\TelescopeLens\Support\LensLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use DevSarto\TelescopeLens\Contracts\EmbedderContract;
use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Http\Concerns\EnforcesRateLimit;
use DevSarto\TelescopeLens\Services\BatchAnalysisService;
use DevSarto\TelescopeLens\Services\BatchExpander;
use DevSarto\TelescopeLens\Services\BatchViewService;
use DevSarto\TelescopeLens\Services\EntryQueryService;
use DevSarto\TelescopeLens\Services\FilterBuilder;
use DevSarto\TelescopeLens\Services\QueryProcessorService;
use DevSarto\TelescopeLens\Services\Tracing\JobCorrelation;

class SearchController extends Controller
{
    use EnforcesRateLimit;

    public function __construct(
        private readonly EntryQueryService    $queryService,
        private readonly FilterBuilder        $filterBuilder,
        private readonly BatchViewService     $batchViewService,
        private readonly BatchAnalysisService $analysisService,
        private readonly BatchExpander        $expander,
        private readonly EmbedderContract     $embedder,
        private readonly VectorStore          $vectorStore,
        private readonly QueryProcessorService $processor,
        private readonly JobCorrelation       $correlation,
    ) {}

    /**
     * AI-powered semantic search. Rate-limited. Falls back to SQL LIKE on any pipeline error.
     * Returns recent entries when no query is given.
     */
    public function search(Request $request): JsonResponse {
        if ($limited = $this->enforceRateLimit($request, 'search', config('telescope-lens.rate_limit.search', 100))) {
            return $limited;
        }

        $rawQuery = $request->query('q');
        $limit    = max(1, min((int) $request->query('limit', 50), 100));
        $filters  = $this->filterBuilder->buildFilters($request);

        if (!$rawQuery) {
            $entries = $this->batchViewService->getRecentEntries($filters, $limit);
            return response()->json([
                'entries'  => $entries,
                'total'    => count($entries),
                'has_more' => false,
                'type'     => 'recent',
            ]);
        }

        try {
            $intent = $this->processor->process($rawQuery);

            $mergedFilters = array_merge($intent->filters, array_filter($filters));
            if ($intent->timeHint && empty($mergedFilters['date_range'])) {
                $mergedFilters['date_range'] = ['from' => $this->filterBuilder->resolveTimeRange($intent->timeHint)];
            }

            $vector        = $this->embedder->embed($intent->cleanedQuery);
            $indexOnly     = $filters['index_only'] ?? true;
            $vectorFilters = $this->filterBuilder->filtersToQdrant($mergedFilters);
            $vectorExclude = array_values(array_filter($intent->exclude, 'is_string'));

            $ids = $indexOnly
                ? $this->vectorStore->searchIndexableEntries($vector, $vectorFilters, $vectorExclude, $limit)
                : $this->vectorStore->search($vector, $vectorFilters, $vectorExclude, $limit);

            if (!empty($ids) && config('telescope-lens.batch_expansion.enabled', true)) {
                $ids = $this->expander->expand($ids, (int) config('telescope-lens.batch_expansion.max_siblings', 50));
            }

            if (empty($ids)) {
                $entries = $this->queryService->fallbackSearch($intent->cleanedQuery, $mergedFilters, $limit);
                return response()->json([
                    'entries'         => $entries,
                    'total'           => count($entries),
                    'has_more'        => false,
                    'type'            => 'fallback_search',
                    'query'           => $rawQuery,
                    'processed_query' => $intent->cleanedQuery,
                    'filters_applied' => $intent->filters,
                ]);
            }

            $entries = $this->queryService->fetchVectorMatches($ids, $limit, $mergedFilters, $vectorExclude);

            return response()->json([
                'entries'         => $entries,
                'total'           => count($entries),
                'has_more'        => false,
                'type'            => 'ai_search',
                'query'           => $rawQuery,
                'processed_query' => $intent->cleanedQuery,
                'filters_applied' => $intent->filters,
            ]);
        } catch (\Throwable $e) {
            LensLog::warning('semantic search pipeline failed, falling back to SQL', [
                'query'     => $rawQuery,
                'exception' => $e->getMessage(),
                'class'     => get_class($e),
            ]);
            $entries = $this->queryService->fallbackSearch($rawQuery, $filters, $limit);
            return response()->json([
                'entries'  => $entries,
                'total'    => count($entries),
                'has_more' => false,
                'type'     => 'fallback_search',
                'query'    => $rawQuery,
            ]);
        }
    }

    /**
     * Classic (non-AI) entry listing with filtering and cursor pagination.
     * When a query string is present, performs SQL LIKE search. Otherwise serves
     * batch-view roots (index_only) or a flat recent-entries list.
     */
    public function entries(Request $request): JsonResponse
    {
        $limit    = max(1, min((int) $request->query('limit', 50), 100));
        $filters  = $this->filterBuilder->buildFilters($request);
        $rawQuery = $request->query('q');

        // index_only picks one row per batch for the default view. Telescope also clears
        // should_display_on_index on every earlier occurrence of a repeated exception, so as
        // a filter it would cut "type = exception" (or a keyword search) down to one row per
        // exception, while the type menu counts them all. A list or a search shows every entry.
        $batchRoots = ! $rawQuery && ! empty($filters['index_only']) && empty($filters['type']);
        if (! $batchRoots) {
            unset($filters['index_only']);
        }

        if ($rawQuery) {
            // One row past the page says whether there is a next one.
            $entries = $this->queryService->fallbackSearch($rawQuery, $filters, $limit + 1);
            $hasMore = count($entries) > $limit;
            $entries = array_slice($entries, 0, $limit);
            return response()->json([
                'entries'         => $entries,
                'total'           => count($entries),
                'has_more'        => $hasMore,
                'type'            => 'classic_search',
                'query'           => $rawQuery,
                'filters_applied' => array_filter($filters),
            ]);
        }

        // Batch-view mode: one representative entry per batch.
        // When a type filter is active, fall through to flat list (like Telescope's own Jobs/Exceptions pages).
        if ($batchRoots) {
            [$entries, $hasMore] = $this->batchViewService->getBatchViewRoots($filters, $limit);
        } else {
            $entries = $this->batchViewService->getRecentEntries($filters, $limit + 1);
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

    /** Returns a single entry with same-batch siblings, or 404. */
    public function show(string $uuid): JsonResponse
    {
        $result = $this->queryService->findEntryWithBatch($uuid);

        if ($result === null) {
            return response()->json(['error' => 'Entry not found'], 404);
        }

        return response()->json($result);
    }

    /**
     * Grouped tree view of all entries in a batch, annotated with duplicate/N+1 counts
     * and a DB performance summary.
     */
    public function batchTree(Request $request): JsonResponse
    {
        if ($limited = $this->enforceRateLimit($request, 'inspect')) {
            return $limited;
        }

        $batchId = $request->query('batch_id');
        if (!$batchId) {
            return response()->json(['error' => 'Missing batch_id'], 400);
        }

        // batch_id = execution batch (SPA convention); dispatch_batch_id is optional: a job's
        // run is recognised by its batch alone.
        $context = $this->correlation->forBatch($batchId, $request->query('dispatch_batch_id') ?: null);

        $limit  = max(1, min((int) $request->query('limit', 200), 500));
        $result = $this->batchViewService->buildBatchTree($context, $limit);

        if ($result === null) {
            return response()->json(['error' => 'Batch not found'], 404);
        }

        return response()->json($result);
    }

    /**
     * Flat timeline ordered by sequence ASC. Each entry annotated with delta_ms,
     * own duration, origin file:line, and duplicate/N+1 flags.
     */
    public function sequence(Request $request): JsonResponse
    {
        if ($limited = $this->enforceRateLimit($request, 'inspect')) {
            return $limited;
        }

        $batchId = $request->query('batch_id');
        if (!$batchId) {
            return response()->json(['error' => 'Missing batch_id'], 400);
        }

        // batch_id = execution batch (SPA convention); dispatch_batch_id is optional: a job's
        // run is recognised by its batch alone.
        $context = $this->correlation->forBatch($batchId, $request->query('dispatch_batch_id') ?: null);

        $limit  = max(1, min((int) $request->query('limit', 200), 500));
        $result = $this->batchViewService->buildSequence($context, $limit);

        if ($result === null) {
            return response()->json(['entries' => [], 'total' => 0, 'duration_ms' => 0]);
        }

        return response()->json($result);
    }

    /** Structured performance analysis for a batch: issues, perf summary, primary entry metadata. */
    public function explainBatch(Request $request, string $batchId): JsonResponse
    {
        if ($limited = $this->enforceRateLimit($request, 'inspect')) {
            return $limited;
        }

        $context = $this->correlation->forBatch($batchId, $request->query('dispatch_batch_id') ?: null);
        $result  = $this->batchViewService->buildSequence($context, 500);
        if ($result === null) {
            return response()->json(['error' => 'Batch not found'], 404);
        }

        return response()->json(['batch_id' => $batchId] + $this->analysisService->analyse($result));
    }

    /**
     * Natural-language LLM analysis of a batch's bottlenecks.
     * Falls back to a structured "no LLM" response when unconfigured.
     */
    public function aiExplainBatch(Request $request, string $batchId): JsonResponse
    {
        if ($limited = $this->enforceRateLimit($request, 'ai_explain')) {
            return $limited;
        }

        $context = $this->correlation->forBatch($batchId, $request->query('dispatch_batch_id') ?: null);
        $result  = $this->batchViewService->buildSequence($context, 500);
        if ($result === null) {
            return response()->json(['error' => 'Batch not found'], 404);
        }

        return response()->json($this->analysisService->aiAnalyse($result));
    }

    /** Entries per type, within the time range, user and tag filters that apply to every type. */
    public function types(Request $request): JsonResponse
    {
        $filters = array_intersect_key(
            $this->filterBuilder->buildFilters($request),
            array_flip(['date_range', 'user_id', 'tag']),
        );

        return response()->json(['types' => $this->queryService->getTypeCounts(array_filter($filters))]);
    }

    public function tags(Request $request): JsonResponse
    {
        $tags = $this->queryService->getTagCounts((string) $request->query('q', ''));
        return response()->json(['tags' => $tags]);
    }

    /** Find batches semantically similar to a given batch_id via vector search. */
    public function searchSimilar(Request $request): JsonResponse {
        if ($limited = $this->enforceRateLimit($request, 'similar', config('telescope-lens.rate_limit.similar', 60))) {
            return $limited;
        }

        $batchId = trim((string) $request->query('batch_id', ''));
        if ($batchId === '') {
            return response()->json(['error' => 'batch_id is required'], 400);
        }

        $limit = max(1, min((int) $request->query('limit', 5), 20));

        try {
            // Fetch the source batch's root entry to derive search text
            $rootEntries = $this->batchViewService->getRecentEntries(['batch_id' => $batchId], 1);
            if (empty($rootEntries)) {
                return response()->json(['entries' => [], 'has_more' => false]);
            }

            $root       = $rootEntries[0];
            $searchText = $this->batchViewService->batchSearchText($batchId);

            // Only embed search_text — raw content may contain PII (tokens, emails in URIs).
            if ($searchText === '') {
                return response()->json(['entries' => [], 'has_more' => false]);
            }

            $vector   = $this->embedder->embed($searchText);
            $batchIds = $this->vectorStore->search($vector, [], [], $limit + 1);

            $batchIds = array_values(array_filter($batchIds, fn ($id) => $id !== $batchId));
            $batchIds = array_slice($batchIds, 0, $limit);

            if (empty($batchIds)) {
                return response()->json(['entries' => [], 'has_more' => false]);
            }

            $entries = $this->queryService->fetchPrimariesByBatchIds($batchIds);

            return response()->json([
                'entries'  => $entries,
                'has_more' => false,
            ]);
        } catch (\Throwable $e) {
            LensLog::debug('searchSimilar failed', ['error' => $e->getMessage()]);
            return response()->json(['entries' => [], 'has_more' => false]);
        }
    }
}
