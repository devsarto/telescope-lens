<?php

namespace DevSarto\TelescopeLens\Listeners;

use Illuminate\Support\Facades\Log;
use DevSarto\TelescopeLens\Jobs\IndexBatchJob;

/**
 * TelescopeListener — called by Telescope::afterStoring().
 *
 * MUST never throw — any exception would corrupt Telescope's afterStoring chain.
 *
 * Dispatches IndexBatchJob for each unique batch_id (or synthetic batch for
 * standalone entries). Use an asynchronous queue to move embedding
 * work out of the application process.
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
                if ($this->isTelescopeLensEntry($entry)) {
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
            try {
                Log::warning('telescope-lens: TelescopeListener failed silently', [
                    'class' => $e::class, 'telescope_lens' => true,
                ]);
            } catch (\Throwable) {
                // Logging failures must not interrupt Telescope.
            }
        }
    }

    /**
     * Check if entry is from telescope-lens package (should be excluded).
     */
    protected function isTelescopeLensEntry(object $entry): bool
    {
        $content = is_string($entry->content) ? json_decode($entry->content, true) : ($entry->content ?? []);
        if (! is_array($content)) {
            return false;
        }

        // Exclude request entries to telescope-lens routes
        if ($entry->type === 'request' && isset($content['uri'])) {
            // The prefix as a whole path segment: a prefix of "lens" must not hide /api/lenses/5.
            $prefix = trim((string) config('telescope-lens.route.prefix', 'telescope-lens'), '/');
            if ($prefix !== '' && preg_match('#(^|/)' . preg_quote($prefix, '#') . '(/|\?|$)#', (string) $content['uri']) === 1) {
                return true;
            }
        }

        // Exclude telescope-lens commands
        if ($entry->type === 'command' && isset($content['command'])) {
            if (str_starts_with($content['command'], 'telescope-lens:')) {
                return true;
            }
        }

        return false;
    }
}
