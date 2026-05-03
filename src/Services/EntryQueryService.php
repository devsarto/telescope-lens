<?php

namespace DevSarto\TelescopeLens\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use DevSarto\TelescopeLens\Services\BatchContext;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/**
 * Handles all database queries and filter logic for Telescope entries.
 *
 * Uses the UsesTelescopeDatabase trait for connection management, and delegates
 * all output formatting to EntryFormatterService. Filter building is delegated to
 * FilterBuilder; batch/sequence views are delegated to BatchViewService.
 * Methods in this class return API-ready arrays (via the formatter) so controllers
 * stay thin.
 */
class EntryQueryService
{
    use UsesTelescopeDatabase;

    /** Types that are always secondary — never shown at the top level. */
    public const HIDDEN_ENTRY_TYPES = ['query', 'log', 'gate', 'model', 'cache', 'redis', 'view', 'dump'];

    /** Common filler words stripped from search queries before LIKE matching. */
    private const STOP_WORDS = [
        'get', 'give', 'show', 'find', 'fetch', 'list', 'search', 'look',
        'tell', 'what', 'when', 'where', 'which', 'that', 'this', 'those',
        'related', 'recent', 'latest', 'last', 'first', 'newest', 'oldest',
        'about', 'with', 'from', 'into', 'onto', 'upon', 'over', 'under',
        'also', 'have', 'been', 'were', 'does', 'just', 'only', 'like',
        'some', 'more', 'many', 'much', 'most', 'such', 'each', 'both',
        'there', 'their', 'then', 'than', 'them', 'they', 'your', 'mine',
    ];

    public function __construct(
        private EntryFormatterService $formatter,
        private FilterBuilder         $filterBuilder,
        private BatchViewService      $batchViewService,
    ) {}

    // ─── FilterBuilder delegates ─────────────────────────────────────────────────

    public function buildFilters(Request $request): array
    {
        return $this->filterBuilder->buildFilters($request);
    }

    public function resolveTimeRange(string $timeRange): ?string
    {
        return $this->filterBuilder->resolveTimeRange($timeRange);
    }

    public function getDateTimeFilter(Request $request): ?array
    {
        return $this->filterBuilder->getDateTimeFilter($request);
    }

    public function applyFiltersToBuilder(Builder $builder, array $filters): Builder
    {
        return $this->filterBuilder->applyFiltersToBuilder($builder, $filters);
    }

    public function applyJsonFilter(Builder $builder, string $driver, string $path, mixed $value): void
    {
        $this->filterBuilder->applyJsonFilter($builder, $driver, $path, $value);
    }

    public function applyJsonLikeFilter(Builder $builder, string $driver, string $path, string $value): void
    {
        $this->filterBuilder->applyJsonLikeFilter($builder, $driver, $path, $value);
    }

    public function applyStatusFilter(Builder $builder, string $driver, string $value): void
    {
        $this->filterBuilder->applyStatusFilter($builder, $driver, $value);
    }

    public function filtersToQdrant(array $filters): array
    {
        return $this->filterBuilder->filtersToQdrant($filters);
    }

    // ─── BatchViewService delegates ──────────────────────────────────────────────

    public function getRecentEntries(array $filters = [], int $limit = 50): array
    {
        return $this->batchViewService->getRecentEntries($filters, $limit);
    }

    public function getBatchViewRoots(array $filters, int $limit): array
    {
        return $this->batchViewService->getBatchViewRoots($filters, $limit);
    }

    public function attachBatchStats(array $entries): array
    {
        return $this->batchViewService->attachBatchStats($entries);
    }

    public function buildBatchTree(BatchContext $context, int $limit): ?array
    {
        return $this->batchViewService->buildBatchTree($context, $limit);
    }

    public function buildSequence(BatchContext $context, int $limit): ?array
    {
        return $this->batchViewService->buildSequence($context, $limit);
    }

    // ─── Entry fetching ─────────────────────────────────────────────────────────

    /**
     * Fetch a single entry by UUID along with its sibling entries from the same batch.
     *
     * Returns null when no entry matches the UUID.
     */
    public function findEntryWithBatch(string $uuid): ?array
    {
        $entry = $this->telescopeQuery()->where('uuid', $uuid)->first();

        if (! $entry) {
            return null;
        }

        $relatedByBatch = [];

        if ($entry->batch_id) {
            $content = json_decode($entry->content ?? '{}', true) ?? [];
            $effectiveBatchId = $content['updated_batch_id'] ?? $entry->batch_id;

            $relatedByBatch = $this->telescopeQuery()
                ->where('batch_id', $effectiveBatchId)
                ->where('uuid', '!=', $uuid)
                ->orderBy('created_at')
                ->get(['uuid', 'type', 'created_at'])
                ->toArray();
        }

        return [
            'entry'   => $this->formatter->formatEntry($entry),
            'related' => ['same_batch' => $relatedByBatch],
        ];
    }

    /**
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
     * SQL LIKE fallback search, excluding hidden entry types.
     *
     * Used when the AI search pipeline fails or when the classic /entries endpoint
     * receives a query string.
     *
     * When the query is a multi-word natural-language phrase (e.g. "get me odoo jobs"),
     * meaningful keywords are extracted by stripping stop words and short filler words.
     * Each keyword is then AND-matched against both the `content` blob and the
     * `search_text` column so queries like "odoo jobs" find SyncInvoiceWithOdooJob.
     *
     * Single-word queries fall back to the original exact LIKE behaviour.
     */
    public function fallbackSearch(string $query, array $filters = [], int $limit = 20): array
    {
        $builder = $this->telescopeQuery()
            ->whereNotIn('type', self::HIDDEN_ENTRY_TYPES);

        $keywords = $this->extractSearchKeywords($query);

        if (count($keywords) > 1) {
            // AND-chain: every keyword must appear in content OR search_text
            foreach ($keywords as $kw) {
                $builder->where(function ($q) use ($kw) {
                    $q->where('content', 'LIKE', "%{$kw}%")
                      ->orWhere('search_text', 'LIKE', "%{$kw}%");
                });
            }
        } else {
            $term = $keywords[0] ?? $query;
            $builder->where(function ($q) use ($term) {
                $q->where('content', 'LIKE', "%{$term}%")
                  ->orWhere('search_text', 'LIKE', "%{$term}%");
            });
        }

        $builder = $this->applyFiltersToBuilder($builder, $filters);

        return $builder->limit($limit)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($entry) => $this->formatter->formatEntry($entry))
            ->toArray();
    }

    /**
     * Extract meaningful keywords from a query string for fallback LIKE search.
     *
     * Strips common query filler words (verbs, articles, prepositions) and words
     * shorter than 4 characters, returning the remaining significant terms. If no
     * keywords survive the filter the original query is returned as-is so callers
     * always get at least one term.
     *
     * @return string[]
     */
    private function extractSearchKeywords(string $query): array
    {
        $words = preg_split('/\s+/', trim($query), -1, PREG_SPLIT_NO_EMPTY);

        $keywords = array_values(array_filter(
            $words,
            fn ($w) => strlen($w) >= 4 && !in_array(strtolower($w), self::STOP_WORDS, true),
        ));

        return $keywords ?: [$query];
    }

    /**
     * Return all non-hidden entry types with their counts, ordered by frequency.
     */
    public function getTypeCounts(): array
    {
        return $this->telescopeQuery()
            ->select('type')
            ->selectRaw('COUNT(*) as count')
            ->whereNotIn('type', self::HIDDEN_ENTRY_TYPES)
            ->groupBy('type')
            ->orderByDesc('count')
            ->get()
            ->toArray();
    }

    /**
     * Return tag counts from telescope_entries_tags, optionally filtered by a search string.
     */
    public function getTagCounts(string $search = '', int $limit = 50): array
    {
        $query = \Illuminate\Support\Facades\DB::connection($this->getTelescopeConnection())
            ->table('telescope_entries_tags');

        if ($search !== '') {
            $query->where('tag', 'LIKE', "%{$search}%");
        }

        return $query->select('tag')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('tag')
            ->orderByDesc('count')
            ->limit($limit)
            ->get()
            ->toArray();
    }
}
