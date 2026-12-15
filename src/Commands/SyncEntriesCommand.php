<?php

namespace DevSarto\TelescopeLens\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Jobs\IndexBatchJob;
use DevSarto\TelescopeLens\Support\EmbeddingAvailability;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/**
 * Backfill existing Telescope entries into the vector store.
 *
 * Works at batch granularity: one vector point per unique batch_id.
 * Standalone entries (batch_id IS NULL) are treated as a synthetic single-entry batch.
 *
 * Resume safety: uses the embedded_at checkpoint column on telescope_vectors.
 * Only batch_ids not yet present in telescope_vectors (or all, with --fresh) are processed.
 *
 * Uses a queue by default (dispatches IndexBatchJob). Use --sync to run without a queue.
 */
class SyncEntriesCommand extends Command
{
    use UsesTelescopeDatabase;

    protected $signature = 'telescope-lens:sync-entries
                            {--dry-run  : Preview batch_ids without dispatching jobs}
                            {--fresh    : Re-index all batches, including already-indexed ones; prunes orphan vectors}
                            {--reindex  : DROP and recreate the vector store, then re-index everything (use when switching embedding models or providers)}
                            {--force    : Skip the --reindex confirmation prompt (for scripted/CI use)}
                            {--sync     : Dispatch jobs synchronously (no queue required)}
                            {--limit=   : Only process the N most recent distinct batch_ids}
                            {--type=    : Only process batches whose primary entry type matches (comma-separated)}';

    protected $description = 'Backfill Telescope entries into the vector store (one job per batch).';

    public function __construct(protected VectorStore $vectorStore)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $dryRun  = $this->option('dry-run');
        $reindex = $this->option('reindex');
        $fresh   = $this->option('fresh') || $reindex; // --reindex implies --fresh
        $sync    = $this->option('sync');
        $limit   = $this->option('limit') ? (int) $this->option('limit') : null;
        $types   = $this->option('type')
            ? array_map('trim', explode(',', $this->option('type')))
            : null;

        $this->newLine();
        $this->line('<fg=cyan;options=bold>🔄  Telescope Lens — Sync Entries</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->newLine();

        if ($dryRun) {
            $this->components->warn('Dry-run mode — no jobs will be dispatched.');
            $this->newLine();
        }

        // ── --reindex: drop and recreate the vector store ───────────────────
        if ($reindex && ! $dryRun) {
            $this->components->warn('⚠  --reindex: ALL existing vectors will be permanently deleted and re-indexed.');
            if (! $this->option('force') && ! $this->confirm('Are you sure you want to drop and recreate the vector store?', false)) {
                $this->components->info('Aborted.');
                return Command::SUCCESS;
            }

            $ok = false;
            $this->components->task('Resetting vector store', function () use (&$ok) {
                try {
                    $ok = $this->vectorStore->reset();
                } catch (\Throwable $e) {
                    Log::error('telescope-lens: vector store reset failed', ['exception' => $e->getMessage()]);
                    $ok = false;
                }
                return $ok;
            });

            if (! $ok) {
                $this->components->error('Vector store reset failed. Check your connection and logs.');
                return Command::FAILURE;
            }

            $this->newLine();
        }

        if (! $dryRun) {
            if ($reason = EmbeddingAvailability::unavailableReason()) {
                $this->components->warn($reason);
                $this->line('  Only the keyword search text will be written; no vectors will be created.');
                $this->newLine();
            }

            // An explicit sync is a request to try again now, not after the failure pause.
            EmbeddingAvailability::resume();
        }

        // ── Collect distinct batch_ids to process ───────────────────────────
        $telescopeConn = $this->getTelescopeConnection();

        // Self-heal: ensure the checkpoint table exists. Pre-v2 installs may have
        // recorded the 000002 migration as run while it was still a no-op on
        // non-pgvector drivers, leaving the table missing.
        if (! \Illuminate\Support\Facades\Schema::connection($telescopeConn)->hasTable('telescope_vectors')) {
            $this->components->warn('telescope_vectors checkpoint table missing — creating it now…');
            try {
                \Illuminate\Support\Facades\Schema::connection($telescopeConn)->create('telescope_vectors', function (\Illuminate\Database\Schema\Blueprint $table) {
                    $table->string('uuid', 36)->primary();
                    $table->string('type', 50)->index();
                    $table->text('content')->nullable();
                    $table->string('content_hash', 32)->nullable();
                    $table->string('batch_id', 36)->nullable();
                    $table->string('family_hash', 64)->nullable();
                    $table->boolean('should_display_on_index')->default(true);
                    $table->json('tags')->nullable();
                    $table->timestamp('created_at')->nullable();
                    $table->timestamp('embedded_at')->nullable();
                    $table->index('batch_id');
                    $table->index('created_at');
                });
                $this->components->info('Created telescope_vectors on connection ' . $telescopeConn);
            } catch (\Throwable $e) {
                $this->components->error("Could not create telescope_vectors: {$e->getMessage()}");
                $this->line('  Run <fg=cyan>php artisan migrate</> on the telescope DB connection, or create the table manually.');
                return Command::FAILURE;
            }
        }

        // Batched entries: group by batch_id, pick earliest sequence as representative.
        // For --type: keep only batch_ids that have at least one entry of the given types
        // (existence check, not MAX(type) approximation).
        $batchQuery = $this->telescopeQuery()
            ->whereNotNull('batch_id')
            ->select('batch_id')
            ->selectRaw('MIN(sequence) as min_seq')
            ->groupBy('batch_id');

        if ($types) {
            $batchQuery->whereIn('batch_id', function ($sub) use ($types) {
                $sub->select('batch_id')
                    ->from('telescope_entries')
                    ->whereIn('type', $types)
                    ->whereNotNull('batch_id');
            });
        }

        $batches = $batchQuery->orderByDesc('min_seq')->get();

        // Standalone entries (batch_id IS NULL) each become a synthetic batch keyed by uuid.
        $standaloneQuery = $this->telescopeQuery()->whereNull('batch_id')->select('uuid', 'type');
        if ($types) {
            $standaloneQuery->whereIn('type', $types);
        }
        $standalones = $standaloneQuery->orderByDesc('sequence')->get();

        // Apply --limit across the combined set (not independently per collection).
        if ($limit) {
            // Merge by descending min_seq / sequence so we honour recency, then cap.
            $combined = $batches->map(fn ($b) => ['kind' => 'batch', 'id' => $b->batch_id, 'seq' => $b->min_seq])
                ->concat($standalones->map(fn ($e) => ['kind' => 'standalone', 'id' => $e->uuid, 'seq' => null]))
                ->take($limit);

            $batchIds     = $combined->where('kind', 'batch')->pluck('id')->flip()->toArray();
            $standaloneIds = $combined->where('kind', 'standalone')->pluck('id')->flip()->toArray();

            $batches     = $batches->filter(fn ($b) => isset($batchIds[$b->batch_id]));
            $standalones = $standalones->filter(fn ($e) => isset($standaloneIds[$e->uuid]));
        }

        // ── Resume filter: skip already-indexed batch_ids unless --fresh ────
        if (! $fresh) {
            $alreadyIndexed = DB::connection($telescopeConn)
                ->table('telescope_vectors')
                ->whereNotNull('embedded_at')
                ->pluck('uuid')
                ->flip()
                ->toArray();

            $batches     = $batches->filter(fn ($b) => ! isset($alreadyIndexed[$b->batch_id]));
            $standalones = $standalones->filter(fn ($e) => ! isset($alreadyIndexed[$e->uuid]));
        }

        $total = $batches->count() + $standalones->count();

        if ($total === 0) {
            $this->components->info('Nothing to sync. All entries are already indexed.');
            $this->newLine();
            $this->line('  Tip: use <fg=cyan>--fresh</> to force re-index all entries.');
            $this->newLine();
            return Command::SUCCESS;
        }

        $this->line("  Found <fg=white;options=bold>{$total}</> batch(es) to index.");
        if (! $sync && ! $dryRun) {
            $this->line('  Jobs dispatched to queue: <fg=cyan>' . (config('telescope-lens.queue.name') ?: 'default') . '</>');
            $this->line('  Use <fg=cyan>--sync</> to run without a queue worker.');
        }
        $this->newLine();

        // ── Prune orphan vectors on --fresh ─────────────────────────────────
        if ($fresh && ! $dryRun) {
            $this->components->task('Pruning orphan vectors', function () use ($telescopeConn) {
                $liveBatchIds = $this->telescopeQuery()
                    ->whereNotNull('batch_id')
                    ->distinct()
                    ->pluck('batch_id')
                    ->toArray();
                $liveUuids = $this->telescopeQuery()
                    ->whereNull('batch_id')
                    ->pluck('uuid')
                    ->toArray();
                $liveIds = array_merge($liveBatchIds, $liveUuids);

                DB::connection($telescopeConn)
                    ->table('telescope_vectors')
                    ->whereNotIn('uuid', $liveIds)
                    ->delete();
            });
            $this->newLine();
        }

        // ── Dispatch jobs ────────────────────────────────────────────────────
        $dispatched = 0;
        $failed     = 0;
        $startTime  = microtime(true);

        $this->withProgressBar(
            $batches->concat($standalones->map(fn ($e) => (object) [
                'batch_id'     => null,
                'synthetic_id' => $e->uuid,
            ])),
            function ($item) use ($dryRun, $sync, $fresh, &$dispatched, &$failed) {
                try {
                    $isSynthetic = isset($item->synthetic_id);
                    $id = $isSynthetic ? $item->synthetic_id : $item->batch_id;

                    if ($dryRun) {
                        $dispatched++;
                        return;
                    }

                    // --fresh / --reindex: embed again even though the text is unchanged.
                    if ($sync) {
                        IndexBatchJob::dispatchSync($id, $isSynthetic, $fresh);
                    } else {
                        IndexBatchJob::dispatch($id, $isSynthetic, $fresh);
                    }
                    $dispatched++;
                } catch (\Throwable $e) {
                    $failed++;
                    Log::warning('telescope-lens: SyncEntriesCommand job dispatch failed', [
                        'exception' => $e->getMessage(),
                    ]);
                }
            }
        );

        $elapsed = round(microtime(true) - $startTime, 2);

        $this->newLine(2);
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');

        $this->table(
            ['Result', 'Count'],
            [
                [$dryRun ? 'Would dispatch' : ($sync ? 'Processed' : 'Dispatched'), $dispatched],
                ['Failed',     $failed],
                ['Total time', "{$elapsed}s"],
            ]
        );

        if ($failed > 0) {
            $this->components->warn("{$failed} dispatch(es) failed. Check your queue connection and logs.");
        }

        if ($dryRun) {
            $this->components->warn('Dry-run complete — nothing was written.');
        } elseif (! $sync) {
            $this->components->info('Jobs queued. Run your queue worker to complete indexing.');
            $this->line('  <fg=yellow>php artisan queue:work</>');
        }

        $this->newLine();
        return Command::SUCCESS;
    }
}
