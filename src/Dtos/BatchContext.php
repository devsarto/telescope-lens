<?php

namespace DevSarto\TelescopeLens\Dtos;

/**
 * Encapsulates the dispatch/execution batch duality for async queued jobs.
 *
 * Async jobs have two batch IDs: dispatch (batch_id column — where the job entry lives)
 * and execution (content.updated_batch_id — the worker's own batch of queries/logs).
 * For sync jobs and all other entry types, only the dispatch batch exists.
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

    /** Build from explicit IDs. Pass null for $executionBatchId on sync jobs or when only one ID is available. */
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
