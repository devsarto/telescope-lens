<?php

namespace DevSarto\TelescopeLens\Services;

use DevSarto\TelescopeLens\Support\Like;
use DevSarto\TelescopeLens\Enums\EntryType;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/** Entry-level DB queries: single lookup, vector match hydration, fallback search, type/tag counts. */
class EntryQueryService
{
    use UsesTelescopeDatabase;

    /** Common filler words stripped from search queries before LIKE matching. */
    private const STOP_WORDS = [
        'get', 'give', 'show', 'find', 'fetch', 'list', 'search', 'look',
        'tell', 'what', 'when', 'where', 'which', 'that', 'this', 'those',
        'related', 'recent', 'latest', 'last', 'first', 'newest', 'oldest',
        'about', 'with', 'from', 'into', 'onto', 'upon', 'over', 'under',
        'also', 'have', 'been', 'were', 'does', 'just', 'only', 'like',
        'some', 'more', 'many', 'much', 'most', 'such', 'each', 'both',
        'there', 'their', 'then', 'than', 'them', 'they', 'your', 'mine',
        'the', 'and', 'for', 'are', 'was', 'all', 'any', 'but', 'not', 'you',
        'how', 'why', 'who', 'see', 'has', 'had', 'its', 'our',
    ];

    public function __construct(
        private readonly EntryFormatterService $formatter,
        private readonly FilterBuilder         $filterBuilder,
        private readonly BatchViewService      $batchViewService,
    ) {}

    /** Returns the entry and same-batch siblings, or null if the UUID is not found. */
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

    /** Hydrates a UUID list; re-applies SQL filters so AI search results still respect date/type/etc. */
    public function fetchEntriesWithDetails(array $uuids, int $limit = 100, array $filters = []): array
    {
        if (empty($uuids)) {
            return [];
        }

        $builder = $this->telescopeQuery()
            ->whereIn('uuid', array_slice($uuids, 0, $limit))
            ->orderBy('created_at', 'desc');

        if (!empty($filters)) {
            $builder = $this->filterBuilder->applyFiltersToBuilder($builder, $filters);
        }

        return $builder->get()
            ->map(fn ($entry) => $this->formatter->formatEntry($entry))
            ->toArray();
    }

    /**
     * Maps vector store IDs (batch_id or uuid) to the best representative SQL entry per batch.
     * Exclude list is enforced at SQL level so batch siblings cannot smuggle excluded types in.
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
            && in_array($queryFilters['type'], EntryType::hiddenValues(), true);

        $builder = $this->telescopeQuery()
            ->where(function ($q) use ($ids) {
                $q->whereIn('batch_id', $ids)
                  ->orWhereIn('uuid', $ids);
            });

        // Skip visibility filter when the caller explicitly requests a hidden type.
        if (!$explicitHiddenType) {
            $builder->where('should_display_on_index', 1)
                    ->whereNotIn('type', EntryType::hiddenValues());
        }

        $exclude = array_values(array_filter($exclude, 'is_string'));
        if (!empty($exclude)) {
            $builder->whereNotIn('type', $exclude);
        }

        if (!empty($queryFilters)) {
            $builder = $this->filterBuilder->applyFiltersToBuilder($builder, $queryFilters);
        }

        $rows = $builder->get();

        $ordered = [];
        foreach ($ids as $id) {
            $best = $this->pickBestPerBatch($rows->all(), $id);
            if ($best !== null) {
                $ordered[] = $this->formatter->formatEntry($best);
            }
        }

        return $this->batchViewService->attachBatchStats($ordered);
    }

    /** Returns the best representative entry per batch (request > job > command > schedule > exception), preserving input order. */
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
            ->where(fn ($q) => $this->listed($q))
            ->get();

        $ordered = [];
        foreach ($batchIds as $id) {
            $best = $this->pickBestPerBatch($rows->all(), $id);
            if ($best !== null) {
                $ordered[] = $this->formatter->formatEntry($best);
            }
        }

        return $this->batchViewService->attachBatchStats($this->batchViewService->asJobRuns($ordered));
    }

    /**
     * SQL LIKE fallback search. Multi-word queries are split into keywords (stop words removed)
     * and AND-matched on content + search_text. Used when the AI pipeline fails or is bypassed.
     */
    public function fallbackSearch(string $query, array $filters = [], int $limit = 20): array
    {
        $builder = $this->telescopeQuery()
            ->where(fn ($q) => $this->listed($q));

        $keywords = $this->extractSearchKeywords($query);

        // Every keyword has to appear, in the entry's own content or in its batch's search text.
        foreach (count($keywords) > 1 ? $keywords : [$keywords[0] ?? $query] as $term) {
            $builder->where(function ($q) use ($term) {
                Like::contains($q, 'content', $term);
                Like::contains($q, 'search_text', $term, 'or');

                // Content is stored as JSON, where `App\Models\User` is written with doubled backslashes.
                if (($escaped = Like::jsonEscaped($term)) !== $term) {
                    Like::contains($q, 'content', $escaped, 'or');
                }
            });
        }

        $builder = $this->filterBuilder->applyFiltersToBuilder($builder, $filters);

        // By sequence: created_at holds whole seconds, and Load more pages on before_sequence.
        $rows = $builder->limit($limit)
            ->orderBy('sequence', 'desc')
            ->get()
            ->map(fn ($entry) => $this->formatter->formatEntry($entry))
            ->toArray();

        // A row holding its batch's search text stands for the batch: for a worker's, the job's run.
        return $this->batchViewService->asJobRuns($rows, fn (array $row) => ($row['search_text'] ?? null) !== null);
    }

    /**
     * Rows a search lists: the visible types, and a hidden row holding its batch's search text,
     * which stands for the batch (a queued job's run of queries only).
     */
    private function listed(\Illuminate\Database\Query\Builder $q): \Illuminate\Database\Query\Builder
    {
        return $q->whereNotIn('type', EntryType::hiddenValues())->orWhereNotNull('search_text');
    }

    /** Strips stop words and short tokens from a query, returning meaningful keywords. */
    private function extractSearchKeywords(string $query): array
    {
        $words = preg_split('/\s+/', trim($query), -1, PREG_SPLIT_NO_EMPTY);

        $keywords = array_values(array_filter(
            $words,
            // Short words are filler, except codes and names such as 500, SKU or PUT.
            fn ($w) => (strlen($w) >= 3 || preg_match('/\d/', $w)) && !in_array(strtolower($w), self::STOP_WORDS, true),
        ));

        return $keywords ?: [$query];
    }

    /**
     * Return all non-hidden entry types with their counts, ordered by frequency.
     */
    /**
     * Entries per type. Given the Explore filters, counts only what they leave, so a
     * type's number matches the list it opens; type-specific filters (status, method,
     * level) are the caller's to leave out.
     */
    public function getTypeCounts(array $filters = []): array
    {
        return $this->filterBuilder->applyFiltersToBuilder($this->telescopeQuery(), $filters)
            ->select('type')
            ->selectRaw('COUNT(*) as count')
            ->whereNotIn('type', EntryType::hiddenValues())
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
        $query = $this->telescopeQuery('telescope_entries_tags');

        if ($search !== '') {
            Like::contains($query, 'tag', $search);
        }

        return $query->select('tag')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('tag')
            ->orderByDesc('count')
            ->limit($limit)
            ->get()
            ->toArray();
    }

    /** Returns the highest-priority row for a batch/uuid key (request > job > command > schedule > exception). */
    private function pickBestPerBatch(array $rows, string $id): ?object
    {
        $priority = ['request' => 1, 'job' => 2, 'command' => 3, 'schedule' => 4, 'exception' => 5];
        $best     = null;

        foreach ($rows as $entry) {
            $key = $entry->batch_id ?: $entry->uuid;
            if ($key !== $id) {
                continue;
            }

            $entryPriority   = $priority[$entry->type] ?? 99;
            $currentPriority = $best ? ($priority[$best->type] ?? 99) : PHP_INT_MAX;

            if ($best === null
                || $entryPriority < $currentPriority
                || ($entryPriority === $currentPriority && $entry->sequence < $best->sequence)) {
                $best = $entry;
            }
        }

        return $best;
    }
}
