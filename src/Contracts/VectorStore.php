<?php

namespace DevSarto\TelescopeLens\Contracts;

use DevSarto\TelescopeLens\Dtos\VectorPoint;

interface VectorStore
{
    /**
     * Upsert a batch of vector points.
     *
     * @param VectorPoint[] $points
     */
    public function upsertBatch(array $points): bool;

    /**
     * Search by vector similarity. Returns matched UUIDs/batch IDs.
     *
     * @param float[]             $vector
     * @param array<string,mixed> $filters  must-match conditions
     * @param array<string,mixed> $exclude  must-not conditions
     * @return string[]
     */
    public function search(array $vector, array $filters = [], array $exclude = [], int $limit = 20): array;

    /**
     * Search restricted to should_display_on_index=true entries.
     *
     * @param float[]             $vector
     * @param array<string,mixed> $filters
     * @param array<string,mixed> $exclude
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

    /**
     * Drop and recreate the vector store using the current configured dimensions.
     * All existing vectors are permanently deleted. Use when switching embedding
     * models or providers that produce a different vector dimension.
     */
    public function reset(): bool;
}
