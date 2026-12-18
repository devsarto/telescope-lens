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

            // The tag is only a pointer: the entry it names must exist, and be a request.
            $entry = $this->telescopeQuery()->where('uuid', $uuid)->where('type', 'request')->first(['batch_id']);
            if ($entry === null) {
                return null;
            }

            return ['entry_uuid' => $uuid, 'batch_id' => is_string($entry->batch_id) ? $entry->batch_id : null];
        } catch (\Throwable) {
            return null;
        }
    }
}
