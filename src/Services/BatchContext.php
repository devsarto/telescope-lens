<?php

namespace DevSarto\TelescopeLens\Services;

/**
 * Encapsulates the dispatch/execution batch duality for async queued jobs.
 *
 * Telescope stores async jobs with two distinct batch IDs:
 *   - dispatch  (batch_id column)      : the request/schedule/command that dispatched the job
 *   - execution (content.updated_batch_id): the worker's own batch — queries, logs, models
 *
 * For sync jobs / non-job entries, only the dispatch batch exists (execution = null).
 *
 * Usage:
 *   $ctx = BatchContext::fromEntry($dbRow);
 *   $ctx->workBatchId();     // execution if async, dispatch otherwise
 *   $ctx->isAsync();         // true when two separate batches exist
 */
final class BatchContext
{
    public function __construct(
        /** The batch_id column value — where this job entry itself lives. */
        public readonly string  $dispatchBatchId,
        /** content.updated_batch_id — only set for async jobs that have already run. */
        public readonly ?string $executionBatchId,
    ) {}

    /**
     * Build from a raw Telescope DB row (stdClass with batch_id and content columns).
     */
    public static function fromEntry(object $entry): self
    {
        $dispatchBatchId = $entry->batch_id ?? '';
        $content         = json_decode($entry->content ?? '{}', true) ?? [];
        $updatedBatchId  = $content['updated_batch_id'] ?? null;

        // Only treat as async when updated_batch_id is actually a different batch.
        $executionBatchId = ($updatedBatchId && $updatedBatchId !== $dispatchBatchId)
            ? $updatedBatchId
            : null;

        return new self($dispatchBatchId, $executionBatchId);
    }

    /**
     * Build from explicit IDs (e.g. from HTTP query params already extracted by the controller).
     * Pass $executionBatchId = null for sync jobs or when the caller only has one ID.
     */
    public static function fromIds(string $dispatchBatchId, ?string $executionBatchId = null): self
    {
        $execution = ($executionBatchId && $executionBatchId !== $dispatchBatchId)
            ? $executionBatchId
            : null;

        return new self($dispatchBatchId, $execution);
    }

    /** True when the job ran in a separate worker process (execution batch ≠ dispatch batch). */
    public function isAsync(): bool
    {
        return $this->executionBatchId !== null;
    }

    /**
     * The batch to query for execution entries.
     * - Async jobs  → executionBatchId (worker run: queries, logs, models)
     * - Sync / rest → dispatchBatchId  (everything in one batch)
     */
    public function workBatchId(): string
    {
        return $this->executionBatchId ?? $this->dispatchBatchId;
    }
}
