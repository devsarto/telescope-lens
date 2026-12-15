<?php

namespace DevSarto\TelescopeLens\Services;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

class BatchExpander
{
    use UsesTelescopeDatabase;

    /**
     * Validate and cap IDs returned by the vector store before hydration.
     *
     * The vector store stores one point per batch using batch_id as the Qdrant
     * point ID, so $ids here are batch_ids (not entry UUIDs). This method:
     *  1. Confirms which IDs are real batch_ids present in telescope_entries.
     *  2. Caps the batch_id list at $maxSiblings to bound the hydration query.
     *  3. Passes through any IDs not found as batch_ids — these are synthetic
     *     entry UUIDs (standalone entries stored with uuid as the vector point ID)
     *     and must be preserved so fetchVectorMatches can hydrate them via
     *     orWhereIn('uuid', ...).
     *
     * fetchVectorMatches + pickBestPerBatch key entries by ($entry->batch_id ?: $entry->uuid),
     * so the output of this method MUST contain batch_ids (not entry UUIDs) for
     * batched entries, or the hydration step will find nothing.
     */
    public function expand(array $ids, int $maxSiblings = 50): array
    {
        if (empty($ids)) {
            return [];
        }

        $foundBatchIds = $this->telescopeQuery()
            ->whereIn('batch_id', $ids)
            ->whereNotNull('batch_id')
            ->distinct()
            ->pluck('batch_id')
            ->all();

        // IDs not found as batch_ids are synthetic entry UUIDs — preserve them.
        $notFoundIds = array_values(array_diff($ids, $foundBatchIds));

        return array_values(array_unique(array_merge(
            array_slice($foundBatchIds, 0, $maxSiblings),
            $notFoundIds,
        )));
    }
}
