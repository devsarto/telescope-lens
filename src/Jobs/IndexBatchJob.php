<?php

namespace DevSarto\TelescopeLens\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Dtos\VectorPoint;
use DevSarto\TelescopeLens\Services\Embedder;
use DevSarto\TelescopeLens\Traits\GeneratesSearchText;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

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
        public readonly string $telescopeBatchId,
        public readonly bool   $isSynthetic = false,
    ) {
        $this->onConnection(config('telescope-lens.queue.connection'))
             ->onQueue(config('telescope-lens.queue.name', 'default'));
    }

    public function handle(Embedder $embedder, VectorStore $vectorStore): void
    {
        try {
            // Load all entries for this batch
            $entries = $this->telescopeQuery()
                ->where($this->isSynthetic ? 'uuid' : 'batch_id', $this->telescopeBatchId)
                ->orderBy('sequence')
                ->get();

            if ($entries->isEmpty()) {
                return;
            }

            // Compose batch-level search text — primary entry (request/job/command/exception) comes first.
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

            // Idempotency: skip if search_text is unchanged since the last embed.
            // Reads from telescope_entries (present for all backends, unlike telescope_vectors which is pgvector-only).
            $hash = md5($searchText);
            $existingSearchText = $this->telescopeQuery()
                ->where($this->isSynthetic ? 'uuid' : 'batch_id', $this->telescopeBatchId)
                ->value('search_text');

            if ($existingSearchText !== null && md5($existingSearchText) === $hash) {
                return;
            }

            $primary = $sorted->first();

            // Update search_text on all entries in the batch (used by the SQL fallback search path).
            $this->telescopeQuery()
                ->where($this->isSynthetic ? 'uuid' : 'batch_id', $this->telescopeBatchId)
                ->update(['search_text' => $searchText]);

            // Embed and upsert to vector store.
            $vector = $embedder->embed($searchText);

            $createdAt = is_object($primary?->created_at)
                ? $primary->created_at->toDateTimeString()
                : (string) ($primary?->created_at ?? now()->toDateTimeString());

            $vectorStore->upsertBatch([new VectorPoint(
                uuid:    $this->telescopeBatchId,
                vector:  $vector,
                payload: [
                    'type'        => $primary?->type,
                    'batch_id'    => $this->isSynthetic ? null : $this->telescopeBatchId,
                    'family_hash' => $primary?->family_hash ?? null,
                    'created_at'  => $createdAt,
                    // content retained for pgvector hybrid-search column; QdrantService strips it via qdrantPayload()
                    'content'     => $searchText,
                ],
            )]);

        } catch (\Throwable $e) {
            Log::warning('telescope-lens: IndexBatchJob failed', [
                'batch_id'  => $this->telescopeBatchId,
                'exception' => $e->getMessage(),
                'class'     => get_class($e),
            ]);
            // Re-throw so the queue worker retries up to $this->tries times.
            throw $e;
        }
    }
}
