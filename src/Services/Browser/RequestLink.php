<?php

namespace DevSarto\TelescopeLens\Services\Browser;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/** Finds the Telescope request entry a browser error's request id belongs to. */
final class RequestLink
{
    use UsesTelescopeDatabase;

    /** @return array{entry_uuid: string, batch_id: ?string}|null  Null: not stored (yet), never recorded, or no Telescope here. */
    public function find(string $id): ?array
    {
        try {
            $uuid = $this->telescopeQuery('telescope_entries_tags')->where('tag', RequestId::tag($id))->value('entry_uuid');
            if (! is_string($uuid)) {
                return null;
            }

            $batch = $this->telescopeQuery()->where('uuid', $uuid)->value('batch_id');

            return ['entry_uuid' => $uuid, 'batch_id' => is_string($batch) ? $batch : null];
        } catch (\Throwable) {
            return null;
        }
    }
}
