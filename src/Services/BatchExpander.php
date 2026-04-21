<?php

namespace DevSarto\TelescopeSarto\Services;

use Illuminate\Support\Facades\DB;
use DevSarto\TelescopeSarto\Traits\UsesTelescopeDatabase;

class BatchExpander
{
    use UsesTelescopeDatabase;

    /** Priority ordering for result sorting: lower index = higher priority */
    private const TYPE_PRIORITY = ['exception', 'request', 'job', 'query'];

    /**
     * Expand a list of UUIDs to include all siblings from the same batches.
     *
     * @param  string[] $uuids
     * @return string[] Expanded list of UUIDs, prioritised by type
     */
    public function expand(array $uuids, int $maxSiblings = 50): array
    {
        if (empty($uuids)) {
            return [];
        }

        // Fetch batch_ids for the seed UUIDs
        $batchIds = $this->telescopeQuery()
            ->whereIn('uuid', $uuids)
            ->whereNotNull('batch_id')
            ->pluck('batch_id')
            ->unique()
            ->values()
            ->toArray();

        if (empty($batchIds)) {
            return $uuids;
        }

        // Fetch all siblings from those batches
        $siblings = $this->telescopeQuery()
            ->whereIn('batch_id', $batchIds)
            ->orderByRaw($this->typePriorityOrderBy())
            ->orderBy('created_at')
            ->limit($maxSiblings)
            ->get(['uuid', 'type'])
            ->toArray();

        $expanded = array_map(fn ($row) => $row->uuid ?? $row['uuid'], $siblings);

        // Include original UUIDs that may have had no batch_id
        foreach ($uuids as $uuid) {
            if (!in_array($uuid, $expanded, true)) {
                $expanded[] = $uuid;
            }
        }

        return array_values(array_unique($expanded));
    }

    private function typePriorityOrderBy(): string
    {
        $cases = [];
        foreach (self::TYPE_PRIORITY as $i => $type) {
            $cases[] = "WHEN '{$type}' THEN {$i}";
        }
        $fallback = count(self::TYPE_PRIORITY);

        return "CASE type " . implode(' ', $cases) . " ELSE {$fallback} END";
    }
}
