<?php

namespace DevSarto\TelescopeSarto\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use DevSarto\TelescopeSarto\Contracts\VectorStore;
use DevSarto\TelescopeSarto\Services\Embedder;
use DevSarto\TelescopeSarto\Traits\GeneratesSearchText;
use DevSarto\TelescopeSarto\Traits\UsesTelescopeDatabase;

/**
 * Queued job that composes a batch-level search text, embeds it, and upserts to the vector store.
 *
 * Keyed on batch_id. Standalone entries (batch_id IS NULL) receive a synthetic batch_id equal
 * to the entry's own uuid. The job is idempotent: if the composed search_text hash has not
 * changed since the last run it skips the embedding call.
 *
 * Dispatched by TelescopeListener after Telescope stores a batch of entries. Using a queue
 * (default: 'default') keeps embedding latency (50-400ms) off the request lifecycle.
 *
 * Set QUEUE_CONNECTION=sync in .env to run synchronously (useful for local testing).
 */
class IndexBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, GeneratesSearchText, UsesTelescopeDatabase;

    /** @var int Maximum retry attempts if the embedding or vector store call fails. */
    public int $tries = 3;

    /** @var int Seconds to wait before retrying on failure. */
    public int $backoff = 5;

    public function __construct(
        public readonly string $batchId,
        public readonly bool   $isSynthetic = false,
    ) {
        $this->onQueue(config('telescope-sarto.queue.name', 'default'));
    }

    public function handle(Embedder $embedder, VectorStore $vectorStore): void
    {
        try {
            $telescopeConn = $this->getTelescopeConnection();

            // Load all entries for this batch
            $entries = $this->telescopeQuery()
                ->where($this->isSynthetic ? 'uuid' : 'batch_id', $this->batchId)
                ->orderBy('sequence')
                ->get();

            if ($entries->isEmpty()) {
                return;
            }

            // Compose batch-level search text by concatenating per-entry search texts.
            // The primary entry (request / job / command / exception) comes first.
            $primaryTypes = ['request', 'job', 'command', 'schedule', 'exception'];
            $sorted = $entries->sortBy(fn ($e) => ($k = array_search($e->type, $primaryTypes)) !== false ? $k : 99);

            $textParts = [];
            foreach ($sorted as $entry) {
                $textParts[] = $this->generateSearchText($entry);
            }

            // Truncate to ~500 tokens (≈ 2000 chars) to avoid oversized embedding inputs.
            $searchText = implode(' | ', $textParts);
            if (strlen($searchText) > 2000) {
                $searchText = substr($searchText, 0, 2000);
            }

            // Idempotency: skip if search_text has not changed since last embed.
            $hash = md5($searchText);
            $existingHash = DB::connection($telescopeConn)
                ->table('telescope_vectors')
                ->where('uuid', $this->batchId)
                ->value('content_hash');

            if ($existingHash === $hash) {
                return;
            }

            // Identify the primary entry for payload metadata.
            $primary     = $sorted->first();
            $primaryUuid = $primary?->uuid;
            $primaryType = $primary?->type;

            // Decode primary entry content for user_id / status enrichment
            $primaryContent = is_string($primary?->content) ? json_decode($primary->content, true) : ($primary?->content ?? []);
            $userId  = $primaryContent['user']['id'] ?? null;
            $status  = $primaryContent['response_status'] ?? $primaryContent['status'] ?? null;

            // Update search_text on all entries in the batch (SQL search path)
            $this->telescopeQuery()
                ->where($this->isSynthetic ? 'uuid' : 'batch_id', $this->batchId)
                ->update(['search_text' => $searchText]);

            // Embed and upsert
            $vector = $embedder->embed($searchText);

            $now = now()->toDateTimeString();

            $vectorStore->upsertBatch([[
                'uuid'   => $this->batchId,
                'vector' => $vector,
                'payload' => [
                    'type'                    => $primaryType,
                    'content'                 => $searchText,
                    'search_text'             => $searchText,
                    'content_hash'            => $hash,
                    'created_at'              => is_object($primary?->created_at)
                        ? $primary->created_at->toDateTimeString()
                        : (string) ($primary?->created_at ?? $now),
                    'embedded_at'             => $now,
                    'batch_id'                => $this->isSynthetic ? null : $this->batchId,
                    'primary_uuid'            => $primaryUuid,
                    'should_display_on_index' => (bool) ($primary?->should_display_on_index ?? 1),
                    'user_id'                 => $userId,
                    'status'                  => $status ? (string) $status : null,
                ],
            ]]);

        } catch (\Throwable $e) {
            Log::warning('telescope-sarto: IndexBatchJob failed', [
                'batch_id'  => $this->batchId,
                'exception' => $e->getMessage(),
                'class'     => get_class($e),
            ]);
            // Re-throw so the queue worker retries up to $this->tries times.
            throw $e;
        }
    }
}
