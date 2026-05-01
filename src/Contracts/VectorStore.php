<?php

namespace DevSarto\TelescopeSarto\Contracts;

interface VectorStore
{
    /**
     * Upsert a batch of vector points.
     *
     * @param array<int, array{uuid: string, vector: float[], payload: array{type: string, content: string, created_at: string, batch_id?: string|null, family_hash?: string|null, should_display_on_index?: bool, tags?: string[]}}>  $points
     */
    public function upsertBatch(array $points): bool;

    /**
     * Search by vector similarity. Returns matched UUIDs (or batch_ids in batch-granularity mode).
     *
     * @param float[]              $vector
     * @param array<string,mixed>  $filters   must-match conditions
     * @param array<string,mixed>  $exclude   must-not conditions
     * @param int                  $limit
     * @return string[]
     */
    public function search(array $vector, array $filters = [], array $exclude = [], int $limit = 20): array;

    /**
     * Search only entries marked as displayable on the index (should_display_on_index=true).
     *
     * @param float[]              $vector
     * @param array<string,mixed>  $filters
     * @param array<string,mixed>  $exclude
     * @param int                  $limit
     * @return string[]
     */
    public function searchIndexableEntries(array $vector, array $filters = [], array $exclude = [], int $limit = 20): array;

    /**
     * Delete the oldest entries, keeping only the $keep most recent.
     */
    public function pruneKeepRecent(int $keep): int;

    /**
     * Delete all entries created before the given ISO-8601 / date string.
     */
    public function pruneBefore(string $before): int;
}
