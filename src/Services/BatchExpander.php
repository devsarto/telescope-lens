<?php

namespace DevSarto\TelescopeLens\Services;

use Illuminate\Support\Facades\DB;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

class BatchExpander
{
    use UsesTelescopeDatabase;

    /** Priority ordering for result sorting: lower index = higher priority */
    private const TYPE_PRIORITY = ['exception', 'request', 'job', 'query'];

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
        // TYPE_PRIORITY is a class constant — literal interpolation is safe here.
        $fallback = count(self::TYPE_PRIORITY);
        $cases    = [];
        foreach (self::TYPE_PRIORITY as $i => $type) {
            $quoted  = "'" . str_replace("'", "''", $type) . "'";
            $cases[] = "WHEN {$quoted} THEN {$i}";
        }

        return "CASE type " . implode(' ', $cases) . " ELSE {$fallback} END";
    }
}
