<?php

namespace DevSarto\TelescopeLens\Jobs;

use DevSarto\TelescopeLens\Support\LensLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Laravel\Telescope\Telescope;
use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Dtos\VectorPoint;
use DevSarto\TelescopeLens\Services\Embedder;
use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use DevSarto\TelescopeLens\Services\Tracing\JobCorrelation;
use DevSarto\TelescopeLens\Services\VectorTable;
use DevSarto\TelescopeLens\Support\EmbeddingAvailability;
use DevSarto\TelescopeLens\Support\Text;
use DevSarto\TelescopeLens\Traits\GeneratesSearchText;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/**
 * Queued job that composes a batch-level search text, embeds it, and upserts to the vector store.
 *
 * Keyed on batch_id. Standalone entries (batch_id IS NULL) receive a synthetic batch_id equal
 * to the entry's own uuid.
 *
 * Two things are written, and they are tracked separately:
 *
 *   • `telescope_entries.search_text` — always, even with no embedding provider, on the
 *     batch's primary entry (request / job / command / exception). Keyword search reads
 *     it, so it must not wait for (or be undone by) the embedding call.
 *   • the vector — only when an embedding provider is configured and healthy. Success is
 *     recorded in `telescope_vectors` (content_hash + embedded_at), and that checkpoint,
 *     not search_text, decides whether the batch still needs embedding. A failed embed
 *     therefore stays "not embedded" and is retried by the queue and by
 *     `telescope-lens:sync-entries`.
 *
 * Dispatched by TelescopeListener after Telescope stores a batch of entries, on the
 * application's default queue connection unless TELESCOPE_LENS_QUEUE_CONNECTION names
 * another. With the `sync` driver it runs on the request's own process.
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
        /** Embed even if the checkpoint says it is up to date (after the vector store was reset). */
        public readonly bool   $force = false,
    ) {
        $this->onConnection(config('telescope-lens.queue.connection'))
             ->onQueue(config('telescope-lens.queue.name'));
    }

    public function handle(Embedder $embedder, VectorStore $vectorStore): void
    {
        // Lens's own work: its entries are not recorded, and its calls to the embedding
        // provider and the vector store are not the application's traffic on Outbound HTTP.
        PerformanceRecorder::outside(fn () => $this->index($embedder, $vectorStore));

        // The worker still has to delete this job from its queue. Recorded, that query is a new
        // batch, which queues another IndexBatchJob, for ever. Telescope starts recording again
        // with the worker's next job.
        if ($this->job !== null && $this->job->getConnectionName() !== 'sync') {
            Telescope::stopRecording();
        }
    }

    private function index(Embedder $embedder, VectorStore $vectorStore): void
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

            // A queued job's run: the job that ran first, as its entry is stored where it was queued.
            $run       = $this->isSynthetic ? null : app(JobCorrelation::class)->runIn($this->telescopeBatchId);
            $textParts = $run !== null ? [$this->generateSearchText($run->job)] : [];
            foreach ($sorted as $entry) {
                $textParts[] = $this->generateSearchText($entry);
            }

            // Truncate to ~500 tokens (≈ 2000 chars) to avoid oversized embedding inputs.
            $searchText = Text::cut(implode(' | ', $textParts), 2000);

            $hash   = md5($searchText);
            $scope  = fn () => $this->telescopeQuery()
                ->where($this->isSynthetic ? 'uuid' : 'batch_id', $this->telescopeBatchId);

            // 1. Keyword search text — written whenever it changed, with or without embeddings.
            //    One copy, on the batch's primary entry: the text describes the whole batch, and
            //    a copy on each of a few hundred rows multiplied the size of every request.
            $primary            = $sorted->first();
            $existingSearchText = $scope()->whereNotNull('search_text')->value('search_text');
            $textUnchanged      = $existingSearchText !== null && md5($existingSearchText) === $hash;

            if (! $textUnchanged) {
                $this->telescopeQuery()->where('uuid', $primary->uuid)->update(['search_text' => $searchText]);

                // Copies left on sibling rows by an earlier version would keep matching a stale text.
                if ($existingSearchText !== null && ! $this->isSynthetic) {
                    $scope()->where('uuid', '!=', $primary->uuid)->whereNotNull('search_text')->update(['search_text' => null]);
                }
            }

            // 2. Embedding — skipped entirely when no provider is configured.
            if (! EmbeddingAvailability::configured()) {
                return;
            }

            // Already embedded with this exact text? The checkpoint row is the source of truth;
            // installs without the checkpoint table fall back to "text unchanged".
            if (! $this->force) {
                $checkpoint = $this->checkpointHash();

                if ($checkpoint === false ? $textUnchanged : $checkpoint === $hash) {
                    return;
                }
            }

            // Provider recently failed several times in a row: don't add its timeout to this
            // request. The batch stays un-checkpointed, so sync-entries picks it up later.
            if (EmbeddingAvailability::suspended()) {
                return;
            }

            // The family hash that groups this batch with similar ones is the exception's.
            $familyHash = $entries->firstWhere('type', 'exception')?->family_hash
                ?? $primary?->family_hash
                ?? null;

            $createdAt = is_object($primary?->created_at)
                ? $primary->created_at->toDateTimeString()
                : (string) ($primary?->created_at ?? now()->toDateTimeString());

            try {
                $vector = $embedder->embed($searchText);

                $vectorStore->upsertBatch([new VectorPoint(
                    uuid:    $this->telescopeBatchId,
                    vector:  $vector,
                    payload: [
                        'type'         => $primary?->type,
                        'batch_id'     => $this->isSynthetic ? null : $this->telescopeBatchId,
                        'family_hash'  => $familyHash,
                        'created_at'   => $createdAt,
                        'content_hash' => $hash,
                        // content retained for pgvector hybrid-search column; QdrantService strips it via qdrantPayload()
                        'content'      => $searchText,
                    ],
                )]);
            } catch (\Throwable $e) {
                if (EmbeddingAvailability::recordFailure()) {
                    LensLog::warning('embedding keeps failing — paused; keyword search still works', [
                        'pause_seconds' => (int) config('telescope-lens.embedding.failure_cooldown', 300),
                        'exception'     => $e->getMessage(),
                    ]);
                }

                throw $e;
            }

            EmbeddingAvailability::recordSuccess();
            $this->writeCheckpoint($hash, $primary?->type, $familyHash, $createdAt);

        } catch (\Throwable $e) {
            LensLog::warning('IndexBatchJob failed', [
                'batch_id'  => $this->telescopeBatchId,
                'exception' => $e->getMessage(),
                'class'     => get_class($e),
            ]);

            // Retry by releasing the job, never by throwing: a thrown exception is reported,
            // Telescope records it, and the error tracker would open an issue (and alert)
            // about its own search index. The batch stays un-checkpointed either way, so
            // `telescope-lens:sync-entries` picks it up later.
            if ($this->job !== null && $this->job->getConnectionName() !== 'sync' && $this->attempts() < $this->tries) {
                $this->release($this->backoff);
            }
        }
    }

    /**
     * Hash of the text this batch was last embedded with: a string, null when it has never
     * been embedded, or false when the checkpoint table is not available.
     */
    private function checkpointHash(): string|null|false
    {
        try {
            $row = DB::connection(VectorTable::connectionName())
                ->table(VectorTable::NAME)
                ->where('uuid', $this->telescopeBatchId)
                ->first(['content_hash', 'embedded_at']);

            return $row && $row->embedded_at ? (string) $row->content_hash : null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Record a successful embed. The pgvector store writes this row itself (it is the
     * vector row); for every other store the table is a checkpoint only.
     */
    private function writeCheckpoint(string $hash, ?string $type, ?string $familyHash, string $createdAt): void
    {
        if (config('telescope-lens.vector_store.driver') === 'pgvector') {
            return;
        }

        try {
            DB::connection(VectorTable::connectionName())->table(VectorTable::NAME)->updateOrInsert(
                ['uuid' => $this->telescopeBatchId],
                [
                    'type'         => (string) ($type ?? 'unknown'),
                    'content_hash' => $hash,
                    'batch_id'     => $this->isSynthetic ? null : $this->telescopeBatchId,
                    'family_hash'  => $familyHash,
                    'created_at'   => $createdAt,
                    'embedded_at'  => now()->toDateTimeString(),
                ],
            );
        } catch (\Throwable $e) {
            // Checkpoint table missing (migration not run): indexing still worked.
            LensLog::debug('could not write the embedding checkpoint', ['exception' => $e->getMessage()]);
        }
    }
}
