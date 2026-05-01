<?php

namespace DevSarto\TelescopeSarto\Listeners;

use Illuminate\Support\Facades\Log;
use DevSarto\TelescopeSarto\Jobs\IndexBatchJob;

/**
 * TelescopeListener — called by Telescope::afterStoring().
 *
 * MUST never throw — any exception would corrupt Telescope's afterStoring chain.
 *
 * Dispatches IndexBatchJob for each unique batch_id (or synthetic batch for
 * standalone entries). The job runs on the configured queue so embedding
 * latency (50-400ms) never adds to the request response time.
 */
class TelescopeListener
{
    /**
     * Handle a batch of Telescope entries.
     *
     * @param array $entries
     * @return void
     */
    public function handle(array $entries): void
    {
        try {
            $dispatched = [];

            foreach ($entries as $entry) {
                if ($this->isTelescopeSartoEntry($entry)) {
                    continue;
                }

                if (!empty($entry->batch_id)) {
                    // Coalesce — only dispatch once per batch_id per listener call.
                    if (! isset($dispatched[$entry->batch_id])) {
                        IndexBatchJob::dispatch($entry->batch_id, false);
                        $dispatched[$entry->batch_id] = true;
                    }
                } else {
                    // Standalone entry — use its uuid as a synthetic batch_id.
                    IndexBatchJob::dispatch($entry->uuid, true);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('telescope-sarto: TelescopeListener failed silently', [
                'exception' => $e->getMessage(),
                'class'     => get_class($e),
            ]);
        }
    }

    /**
     * Check if entry is from telescope-sarto package (should be excluded).
     */
    protected function isTelescopeSartoEntry(object $entry): bool
    {
        $content = is_string($entry->content) ? json_decode($entry->content, true) : ($entry->content ?? []);

        // Exclude request entries to telescope-sarto routes
        if ($entry->type === 'request' && isset($content['uri'])) {
            if (str_contains($content['uri'], '/telescope-sarto/') || str_contains($content['uri'], 'telescope-sarto')) {
                return true;
            }
        }

        // Exclude telescope-sarto commands
        if ($entry->type === 'command' && isset($content['command'])) {
            if (str_starts_with($content['command'], 'telescope-sarto:')) {
                return true;
            }
        }

        return false;
    }
}
