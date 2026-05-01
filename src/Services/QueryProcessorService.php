<?php

namespace DevSarto\TelescopeSarto\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class QueryProcessorService
{
    public function __construct(protected LLMAdapter $llm) {}

    /**
     * Process a raw user query into structured search intent.
     *
     * @return array{cleaned_query: string, filters: array, exclude: array, time_hint: string|null}
     */
    public function process(string $query): array
    {
        if (!config('telescope-sarto.query_processing.enabled', true)) {
            return $this->fallback($query);
        }

        $cacheKey = 'telescope-sarto:intent:' . md5($query);
        $ttl      = config('telescope-sarto.query_processing.cache_ttl', 3600);

        try {
            return Cache::remember($cacheKey, $ttl, fn () => $this->llm->parseIntent($query));
        } catch (\Throwable $e) {
            Log::warning('telescope-sarto: QueryProcessorService failed, using passthrough fallback', [
                'query'     => $query,
                'exception' => $e->getMessage(),
                'class'     => get_class($e),
            ]);
            return $this->fallback($query);
        }
    }

    private function fallback(string $query): array
    {
        return [
            'cleaned_query' => $query,
            'filters'       => [],
            'exclude'       => [],
            'time_hint'     => null,
        ];
    }
}
