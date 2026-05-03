<?php

namespace DevSarto\TelescopeLens\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use DevSarto\TelescopeLens\Contracts\LLMProvider;
use DevSarto\TelescopeLens\Dtos\SearchIntent;

class QueryProcessorService
{
    public function __construct(protected readonly LLMProvider $llm) {}

    /**
     * Process a raw user query into a typed SearchIntent.
     *
     * On LLM failure the query is returned as-is with no filters so the caller
     * can still perform a vector or fallback SQL search.
     */
    public function process(string $query): SearchIntent
    {
        if (!config('telescope-lens.query_processing.enabled', true)) {
            return $this->fallback($query);
        }

        $cacheKey = 'telescope-lens:intent:' . md5($query);
        $ttl      = config('telescope-lens.query_processing.cache_ttl', 3600);

        try {
            $raw = Cache::remember($cacheKey, $ttl, fn (): array => $this->llm->parseIntent($query));
            return SearchIntent::fromArray($raw);
        } catch (\Throwable $e) {
            Log::warning('telescope-lens: QueryProcessorService failed, using passthrough fallback', [
                'query'     => $query,
                'exception' => $e->getMessage(),
                'class'     => get_class($e),
            ]);
            return $this->fallback($query);
        }
    }

    private function fallback(string $query): SearchIntent
    {
        return new SearchIntent(
            cleanedQuery: $query,
            filters:      [],
            timeHint:     null,
            exclude:      [],
        );
    }
}
