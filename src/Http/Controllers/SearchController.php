<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use DevSarto\TelescopeLens\Contracts\EmbedderContract;
use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Services\BatchContext;
use DevSarto\TelescopeLens\Services\Embedder;
use DevSarto\TelescopeLens\Services\EntryFormatterService;
use DevSarto\TelescopeLens\Services\EntryQueryService;
use DevSarto\TelescopeLens\Services\LLMAdapter;
use DevSarto\TelescopeLens\Services\QueryProcessorService;

class SearchController extends Controller
{
    public function __construct(
        private EntryQueryService     $queryService,
        private EntryFormatterService $formatterService,
        private EmbedderContract      $embedder,
        private VectorStore           $vectorStore,
        private QueryProcessorService $processor,
        private LLMAdapter            $llm,
    ) {}

    /**
     * Per-user/per-IP rate limiter shared by all expensive endpoints.
     * Returns a 429 JsonResponse when the limit is exceeded, or null to proceed.
     */
    private function enforceRateLimit(Request $request, string $bucket, ?int $maxAttemptsOverride = null): ?JsonResponse
    {
        $userId = $request->user()?->id ?? 'guest';
        $key = "telescope-lens:{$bucket}:{$userId}:{$request->ip()}";
        $maxAttempts = $maxAttemptsOverride
            ?? config("telescope-lens.rate_limit.{$bucket}")
            ?? config('telescope-lens.rate_limit.default', 120);

        if (!RateLimiter::attempt($key, (int) $maxAttempts, fn () => true, (int) (config('telescope-lens.rate_limit.per_minutes', 1) * 60))) {
            return response()->json(['error' => 'Rate limit exceeded'], 429);
        }
        return null;
    }

    /**
     * AI-powered semantic search endpoint.
     *
     * Rate-limited per user/IP. When a query is provided, the LLM processes it into intent
     * (cleaned query + hard filters + time hint), which is vectorised and searched via the
     * configured VectorStore. Falls back to SQL LIKE on any pipeline error. Returns recent
     * entries when no query is given.
     */
    public function search(Request $request): JsonResponse {
        if ($limited = $this->enforceRateLimit($request, 'search', config('telescope-lens.rate_limit.search', 100))) {
            return $limited;
        }

        $rawQuery = $request->query('q');
        $limit    = max(1, min((int) $request->query('limit', 50), 100));
        $filters  = $this->queryService->buildFilters($request);

        if (!$rawQuery) {
            $entries = $this->queryService->getRecentEntries($filters, $limit);
            return response()->json([
                'entries'  => $entries,
                'total'    => count($entries),
                'has_more' => false,
                'type'     => 'recent',
            ]);
        }

        try {
            // LLM query processing: parse intent → cleaned_query + hard filters
            // (filter keys are already whitelisted inside LLMAdapter::parseJsonResponse)
            $intent = $this->processor->process($rawQuery);

            // Merge LLM-derived filters with explicit request filters (request params win)
            $mergedFilters = array_merge($intent['filters'], array_filter($filters));
            if ($intent['time_hint'] && empty($mergedFilters['date_range'])) {
                $mergedFilters['date_range'] = ['from' => $this->queryService->resolveTimeRange($intent['time_hint'])];
            }

            $vector        = $this->embedder->embed($intent['cleaned_query']);
            $indexOnly     = $request->query('index_only', 'true') === 'true';
            $vectorFilters = $this->queryService->filtersToQdrant($mergedFilters);
            $vectorExclude = is_array($intent['exclude'])
                ? array_values(array_filter($intent['exclude'], 'is_string'))
                : [];

            $ids = $indexOnly
                ? $this->vectorStore->searchIndexableEntries($vector, $vectorFilters, $vectorExclude, $limit)
                : $this->vectorStore->search($vector, $vectorFilters, $vectorExclude, $limit);

            // When the vector store returns no matches, fall back to keyword SQL search
            // rather than returning an empty result set silently.
            if (empty($ids)) {
                $entries = $this->queryService->fallbackSearch($intent['cleaned_query'], $mergedFilters, $limit);
                return response()->json([
                    'entries'         => $entries,
                    'total'           => count($entries),
                    'has_more'        => false,
                    'type'            => 'fallback_search',
                    'query'           => $rawQuery,
                    'processed_query' => $intent['cleaned_query'],
                    'filters_applied' => $intent['filters'],
                ]);
            }

            // Pass the same exclude list to SQL hydration so batch siblings can't
            // smuggle excluded types past the vector store filter.
            $entries = $this->queryService->fetchVectorMatches($ids, $limit, $mergedFilters, $vectorExclude);

            return response()->json([
                'entries'         => $entries,
                'total'           => count($entries),
                'has_more'        => false,
                'type'            => 'ai_search',
                'query'           => $rawQuery,
                'processed_query' => $intent['cleaned_query'],
                'filters_applied' => $intent['filters'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('telescope-lens: semantic search pipeline failed, falling back to SQL', [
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
     * Classic (non-AI) entry listing endpoint with filtering and cursor pagination.
     *
     * When a query string is present, performs SQL LIKE search on the content column.
     * Otherwise serves batch-view roots (index_only mode, one entry per batch) or a
     * flat recent-entries list. Fetches limit+1 to determine hasMore without a COUNT query.
     */
    public function entries(Request $request): JsonResponse
    {
        $limit    = max(1, min((int) $request->query('limit', 50), 100));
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

        // Batch view: one representative entry per batch.
        // Exception: when a type filter is active the caller wants every individual
        // entry of that type (like Telescope's own Jobs / Exceptions pages), not
        // one-per-batch. In that case fall through to the flat recent-entries path.
        if (!empty($filters['index_only']) && empty($filters['type'])) {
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
     * Return a single entry with its related batch entries.
     *
     * Useful for external integrations and deep-linking to a specific Telescope event.
     * Includes siblings sharing the same batch_id.
     */
    public function show(string $uuid): JsonResponse
    {
        $result = $this->queryService->findEntryWithBatch($uuid);

        if ($result === null) {
            return response()->json(['error' => 'Entry not found'], 404);
        }

        return response()->json($result);
    }

    /**
     * Return a structured tree view of all entries in a batch, grouped by type.
     *
     * Identifies the primary entry (request > job > command > schedule > exception).
     * Annotates query entries with duplicate/N+1 counts. Includes a DB performance summary.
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

        // The SPA passes batch_id = execution batch (execBatchId()), and optionally
        // dispatch_batch_id = the dispatch batch. Build the context accordingly.
        $dispatchBatchId = $request->query('dispatch_batch_id') ?: null;
        $context = $dispatchBatchId
            ? BatchContext::fromIds($dispatchBatchId, $batchId)
            : BatchContext::fromIds($batchId);

        $limit  = max(1, min((int) $request->query('limit', 200), 500));
        $result = $this->queryService->buildBatchTree($context, $limit);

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
        if ($limited = $this->enforceRateLimit($request, 'inspect')) {
            return $limited;
        }

        $batchId = $request->query('batch_id');
        if (!$batchId) {
            return response()->json(['error' => 'Missing batch_id'], 400);
        }

        // The SPA passes batch_id = execution batch (execBatchId()), and optionally
        // dispatch_batch_id = the dispatch batch. Build the context accordingly.
        $dispatchBatchId = $request->query('dispatch_batch_id') ?: null;
        $context = $dispatchBatchId
            ? BatchContext::fromIds($dispatchBatchId, $batchId)
            : BatchContext::fromIds($batchId);

        $limit  = max(1, min((int) $request->query('limit', 200), 500));
        $result = $this->queryService->buildSequence($context, $limit);

        if ($result === null) {
            return response()->json(['entries' => [], 'total' => 0, 'duration_ms' => 0]);
        }

        return response()->json($result);
    }

    /**
     * Produce a structured performance analysis for a batch.
     *
     * Reuses buildSequence data and distils it into an "explain" object
     * suitable for LLM consumption (MCP) or a diagnostic UI panel.
     *
     * Response shape:
     *  {
     *    batch_id, primary_type, primary_summary,
     *    duration_ms, peak_memory_kb,
     *    issues: [{ severity, type, message }],
     *    performance: { total_queries, total_db_ms, slow_queries, n_plus_one_groups, duplicate_groups },
     *    entries_count,
     *  }
     */
    public function explainBatch(Request $request, string $batchId): JsonResponse
    {
        if ($limited = $this->enforceRateLimit($request, 'inspect')) {
            return $limited;
        }

        $limit  = 500;
        $result = $this->queryService->buildSequence(BatchContext::fromIds($batchId), $limit);

        if ($result === null) {
            return response()->json(['error' => 'Batch not found'], 404);
        }

        $summary = $result['summary'] ?? [];
        $issues  = [];

        // Detect N+1 queries
        if (($summary['n_plus_one'] ?? 0) > 0) {
            $issues[] = [
                'severity' => 'high',
                'type'     => 'n_plus_one',
                'message'  => sprintf('%d N+1 query group(s) detected — consider eager loading.', $summary['n_plus_one']),
            ];
        }

        // Detect duplicate query groups (not N+1 level but still worth noting)
        if (($summary['duplicate_groups'] ?? 0) > 0 && ($summary['n_plus_one'] ?? 0) === 0) {
            $issues[] = [
                'severity' => 'medium',
                'type'     => 'duplicate_queries',
                'message'  => sprintf('%d duplicate query group(s) detected.', $summary['duplicate_groups']),
            ];
        }

        // Detect slow individual queries
        if (($summary['slow_count'] ?? 0) > 0) {
            $issues[] = [
                'severity' => 'high',
                'type'     => 'slow_queries',
                'message'  => sprintf('%d slow quer%s detected.', $summary['slow_count'], $summary['slow_count'] > 1 ? 'ies' : 'y'),
            ];
        }

        // High DB time
        $totalDbMs = (float) ($summary['total_db_ms'] ?? 0);
        if ($totalDbMs > 500 && ($summary['slow_count'] ?? 0) === 0) {
            $issues[] = [
                'severity' => 'medium',
                'type'     => 'high_db_time',
                'message'  => sprintf('Total DB time is %sms across %d quer%s.',
                    round($totalDbMs, 1),
                    $summary['total_queries'] ?? 0,
                    ($summary['total_queries'] ?? 0) !== 1 ? 'ies' : 'y',
                ),
            ];
        }

        // High total duration
        $durationMs = (float) ($result['duration_ms'] ?? 0);
        if ($durationMs > 2000) {
            $issues[] = [
                'severity' => 'medium',
                'type'     => 'slow_request',
                'message'  => sprintf('Total batch duration is %sms — exceeds 2s threshold.', round($durationMs, 1)),
            ];
        }

        // Find primary entry summary text
        $primaryEntry   = null;
        $primarySummary = '';
        if ($result['primary_uuid']) {
            foreach ($result['entries'] as $e) {
                if ($e['uuid'] === $result['primary_uuid']) {
                    $primaryEntry = $e;
                    break;
                }
            }
        }
        if ($primaryEntry) {
            $c = is_array($primaryEntry['content'] ?? null) ? $primaryEntry['content'] : (json_decode($primaryEntry['content'] ?? '{}', true) ?? []);
            $primarySummary = match ($primaryEntry['type'] ?? '') {
                'request'  => ($c['method'] ?? '') . ' ' . ($c['uri'] ?? '') . ' → ' . ($c['response_status'] ?? '?'),
                'job'      => ($c['displayName'] ?? $c['job'] ?? 'Job') . ' [' . ($c['status'] ?? '?') . ']',
                'command'  => ($c['command'] ?? 'artisan') . ' exit:' . ($c['exit_code'] ?? '?'),
                'exception'=> ($c['class'] ?? 'Exception') . ': ' . substr($c['message'] ?? '', 0, 100),
                default    => ($primaryEntry['type'] ?? ''),
            };
        }

        if (empty($issues)) {
            $issues[] = ['severity' => 'info', 'type' => 'ok', 'message' => 'No performance issues detected.'];
        }

        return response()->json([
            'batch_id'        => $batchId,
            'primary_type'    => $primaryEntry['type'] ?? null,
            'primary_summary' => $primarySummary,
            'duration_ms'     => $durationMs,
            'peak_memory_kb'  => $summary['peak_memory_kb'] ?? null,
            'entries_count'   => $result['total'],
            'performance'     => [
                'total_queries'    => $summary['total_queries'] ?? 0,
                'total_db_ms'      => round($totalDbMs, 2),
                'slow_queries'     => $summary['slow_count'] ?? 0,
                'n_plus_one_groups'=> $summary['n_plus_one'] ?? 0,
                'duplicate_groups' => $summary['duplicate_groups'] ?? 0,
            ],
            'issues' => $issues,
        ]);
    }

    /**
     * AI Explain — natural-language analysis of a batch's bottlenecks.
     *
     * Heavily rate-limited (more expensive than /explain). Builds a compact JSON
     * digest of the batch (perf summary, top slow queries, duplicate groups,
     * exceptions) and asks the configured LLM to produce a short technical
     * report. Falls back to a structured "no LLM configured" response.
     */
    public function aiExplainBatch(Request $request, string $batchId): JsonResponse
    {
        if ($limited = $this->enforceRateLimit($request, 'ai_explain')) {
            return $limited;
        }

        $result = $this->queryService->buildSequence(BatchContext::fromIds($batchId), 500);
        if ($result === null) {
            return response()->json(['error' => 'Batch not found'], 404);
        }

        $digest = $this->buildBatchDigest($result);

        $driver = (string) config('telescope-lens.llm.driver', '');
        $apiKey = $driver !== ''
            ? (string) config("telescope-lens.llm.{$driver}.api_key", '')
            : '';

        if ($driver === '' || ($driver !== 'ollama' && $apiKey === '')) {
            return response()->json([
                'available' => false,
                'reason'    => 'No LLM driver configured. Set TELESCOPE_AI_PROVIDER and the matching API key.',
                'digest'    => $digest,
            ]);
        }

        $system = "You are a senior Laravel performance engineer. Given a JSON digest of a single Telescope request/job/command batch, produce a brief, technical incident-style report. Be concrete: name the bottleneck (N+1, slow query, exception, queue wait), point at the file:line origin if present, and suggest one or two fixes. No fluff, no greetings. Output plain markdown — short sections with bold headings, max ~180 words.";

        try {
            $body = $this->llm->chat($system, json_encode($digest, JSON_UNESCAPED_SLASHES), 600);
        } catch (\Throwable $e) {
            Log::warning('telescope-lens: AI explain failed', ['error' => $e->getMessage()]);
            return response()->json([
                'available' => false,
                'reason'    => 'AI provider call failed.',
                'digest'    => $digest,
            ]);
        }

        return response()->json([
            'available'   => true,
            'explanation' => $body,
            'digest'      => $digest,
        ]);
    }

    /**
     * Build a small JSON-serialisable digest of a batch suitable for an LLM prompt.
     * Strips unbounded fields (full SQL, full payloads), keeps only short summaries.
     */
    private function buildBatchDigest(array $result): array
    {
        $entries = $result['entries'] ?? [];
        $summary = $result['summary'] ?? [];
        $primary = null;
        if (!empty($result['primary_uuid'])) {
            foreach ($entries as $e) {
                if (($e['uuid'] ?? null) === $result['primary_uuid']) { $primary = $e; break; }
            }
        }

        $primaryDigest = null;
        if ($primary) {
            $c = is_array($primary['content'] ?? null) ? $primary['content'] : [];
            $primaryDigest = match ($primary['type'] ?? '') {
                'request'  => ['kind'=>'request', 'method'=>$c['method'] ?? null, 'uri'=>$c['uri'] ?? null, 'status'=>$c['response_status'] ?? null, 'duration_ms'=>$primary['duration_own_ms'] ?? null],
                'job'      => ['kind'=>'job', 'name'=>$c['displayName'] ?? $c['job'] ?? null, 'status'=>$c['status'] ?? null, 'connection'=>$c['connection'] ?? null, 'queue'=>$c['queue'] ?? null],
                'command'  => ['kind'=>'command', 'command'=>$c['command'] ?? null, 'exit_code'=>$c['exit_code'] ?? null],
                'exception'=> ['kind'=>'exception', 'class'=>$c['class'] ?? null, 'message'=>mb_substr((string)($c['message'] ?? ''), 0, 200)],
                default    => ['kind'=>$primary['type'] ?? 'unknown'],
            };
        }

        // Top 5 slowest queries
        $queries = array_filter($entries, fn ($e) => ($e['type'] ?? null) === 'query' && isset($e['duration_own_ms']));
        usort($queries, fn ($a, $b) => ($b['duration_own_ms'] ?? 0) <=> ($a['duration_own_ms'] ?? 0));
        $topSlow = array_map(function ($q) {
            $c = is_array($q['content'] ?? null) ? $q['content'] : [];
            return [
                'duration_ms' => $q['duration_own_ms'] ?? null,
                'sql'         => mb_substr((string) ($c['sql'] ?? $c['query'] ?? ''), 0, 220),
                'origin'      => $q['origin'] ?? null,
                'is_slow'     => (bool) ($q['is_slow'] ?? false),
                'duplicate_x' => $q['duplicate_count'] ?? 1,
                'is_n_plus_one' => (bool) ($q['is_n_plus_one'] ?? false),
            ];
        }, array_slice($queries, 0, 5));

        // Up to 3 exceptions
        $exceptions = [];
        foreach ($entries as $e) {
            if (($e['type'] ?? null) !== 'exception') continue;
            $c = is_array($e['content'] ?? null) ? $e['content'] : [];
            $exceptions[] = [
                'class'   => $c['class'] ?? 'Exception',
                'message' => mb_substr((string) ($c['message'] ?? ''), 0, 220),
                'origin'  => $e['origin'] ?? null,
            ];
            if (count($exceptions) >= 3) break;
        }

        return [
            'primary'         => $primaryDigest,
            'duration_ms'     => $result['duration_ms'] ?? null,
            'total_entries'   => $result['total'] ?? count($entries),
            'performance'     => [
                'total_queries'    => $summary['total_queries'] ?? 0,
                'total_db_ms'      => $summary['total_db_ms'] ?? 0,
                'slow_count'       => $summary['slow_count'] ?? 0,
                'duplicate_groups' => $summary['duplicate_groups'] ?? 0,
                'n_plus_one'       => $summary['n_plus_one'] ?? 0,
                'peak_memory_kb'   => $summary['peak_memory_kb'] ?? null,
            ],
            'top_slow_queries' => $topSlow,
            'exceptions'       => $exceptions,
        ];
    }

    public function types(): JsonResponse
    {
        return response()->json(['types' => $this->queryService->getTypeCounts()]);
    }

    public function tags(Request $request): JsonResponse
    {
        $tags = $this->queryService->getTagCounts((string) $request->query('q', ''));
        return response()->json(['tags' => $tags]);
    }

    /**
     * Find batches semantically similar to a given batch_id via vector search.
     *
     * Requires vector store to be configured. Falls back to an empty result on
     * any pipeline error so the SPA degrades gracefully.
     */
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
            $rootEntries = $this->queryService->getRecentEntries(['batch_id' => $batchId], 1);
            if (empty($rootEntries)) {
                return response()->json(['entries' => [], 'has_more' => false]);
            }

            $root       = $rootEntries[0];
            $searchText = trim((string) ($root['search_text'] ?? ''));

            // Refuse to embed raw content fallbacks — content may contain PII
            // (tokens, emails inside URIs) and the embedder is third-party HTTP.
            // The indexer's GeneratesSearchText is the only PII-safe source.
            if ($searchText === '') {
                return response()->json(['entries' => [], 'has_more' => false]);
            }

            $vector   = $this->embedder->embed($searchText);
            $batchIds = $this->vectorStore->search($vector, [], [], $limit + 1);

            // Exclude the source batch from results
            $batchIds = array_values(array_filter($batchIds, fn ($id) => $id !== $batchId));
            $batchIds = array_slice($batchIds, 0, $limit);

            if (empty($batchIds)) {
                return response()->json(['entries' => [], 'has_more' => false]);
            }

            // Single-query hydration; preserves vector ranking order
            $entries = $this->queryService->fetchPrimariesByBatchIds($batchIds);

            return response()->json([
                'entries'  => $entries,
                'has_more' => false,
            ]);
        } catch (\Throwable $e) {
            Log::debug('telescope-lens searchSimilar failed', ['error' => $e->getMessage()]);
            return response()->json(['entries' => [], 'has_more' => false]);
        }
    }
}
