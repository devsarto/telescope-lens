<?php

namespace DevSarto\TelescopeLens\Dtos;

/**
 * Structured output of LLM query intent parsing.
 *
 * Produced by QueryProcessorService::process(). All filter keys are pre-validated
 * inside LLMAdapter before this object is constructed.
 */
readonly class SearchIntent
{
    public function __construct(
        public string  $cleanedQuery,
        public array   $filters,
        public ?string $timeHint,
        public array   $exclude,
    ) {}

    /** Build from the raw array returned by LLMAdapter::parseIntent(). */
    public static function fromArray(array $raw): self
    {
        return new self(
            cleanedQuery: (string) ($raw['cleaned_query'] ?? ''),
            filters:      (array)  ($raw['filters']       ?? []),
            timeHint:     isset($raw['time_hint']) && $raw['time_hint'] !== '' ? (string) $raw['time_hint'] : null,
            exclude:      (array)  ($raw['exclude']        ?? []),
        );
    }
}
