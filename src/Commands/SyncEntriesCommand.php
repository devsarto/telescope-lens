<?php

namespace DevSarto\TelescopeSarto\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use DevSarto\TelescopeSarto\Services\Embedder;
use DevSarto\TelescopeSarto\Services\QdrantService;
use DevSarto\TelescopeSarto\Traits\GeneratesSearchText;
use DevSarto\TelescopeSarto\Traits\UsesTelescopeDatabase;

class SyncEntriesCommand extends Command
{
    use GeneratesSearchText, UsesTelescopeDatabase;

    protected $signature = 'telescope-sarto:sync-entries
                            {--dry-run  : Preview entries without syncing to the vector store}
                            {--fresh    : Re-embed entries that already have search_text (force re-sync)}
                            {--limit=   : Only sync the N most recent entries}
                            {--type=    : Only sync specific entry types, comma-separated (e.g. request,exception)}';

    protected $description = 'Backfill Telescope entries into the vector store.';

    public function handle(): int
    {
        $embedder = app(Embedder::class);
        $qdrant   = app(QdrantService::class);
        $dryRun   = $this->option('dry-run');
        $fresh    = $this->option('fresh');
        $limit    = $this->option('limit') ? (int) $this->option('limit') : null;
        $types    = $this->option('type')
            ? array_map('trim', explode(',', $this->option('type')))
            : null;

        $this->newLine();
        $this->line('<fg=cyan;options=bold>🔄  Telescope Sarto — Sync Entries</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->newLine();

        if ($dryRun) {
            $this->components->warn('Dry-run mode — no changes will be written.');
            $this->newLine();
        }

        // Build query
        $query = $this->telescopeQuery()->orderBy('sequence');

        if (! $fresh) {
            $query->whereNull('search_text');
        }
        if ($types) {
            $query->whereIn('type', $types);
        }
        if ($limit) {
            $query->latest('sequence')->limit($limit);
        }

        $total    = $query->count();
        $synced   = 0;
        $skipped  = 0;
        $failed   = 0;
        $startTime = microtime(true);

        if ($total === 0) {
            $this->components->info('Nothing to sync. All entries are already up to date.');
            $this->newLine();
            $this->line('  Tip: use <fg=cyan>--fresh</> to force re-embed all entries.');
            $this->newLine();
            return Command::SUCCESS;
        }

        $this->line("  Found <fg=white;options=bold>{$total}</> entries to sync.");
        $this->newLine();

        $batch     = [];
        $batchSize = 100;

        $flushBatch = function () use (&$batch, $qdrant, $dryRun, &$synced) {
            if (empty($batch)) {
                return;
            }
            if (! $dryRun && method_exists($qdrant, 'upsertBatch')) {
                $qdrant->upsertBatch($batch);
            }
            $synced += count($batch);
            $batch   = [];
        };

        $this->withProgressBar(
            $query->cursor(),
            function ($entry) use ($embedder, $dryRun, &$batch, &$skipped, &$failed, $batchSize, $flushBatch) {
                if ($this->isTelescopeSartoEntry($entry)) {
                    $skipped++;
                    return;
                }

                try {
                    $searchText = $this->generateSearchText($entry);

                    if (! $dryRun) {
                        $this->telescopeQuery()
                            ->where('uuid', $entry->uuid)
                            ->update(['search_text' => $searchText]);
                    }

                    $vector = $embedder->embed($searchText);

                    $tags = DB::connection($this->getTelescopeConnection())
                        ->table('telescope_entries_tags')
                        ->where('entry_uuid', $entry->uuid)
                        ->pluck('tag')
                        ->toArray();

                    $batch[] = [
                        'uuid'    => $entry->uuid,
                        'vector'  => $vector,
                        'payload' => [
                            'type'                    => $entry->type,
                            'content'                 => $searchText,
                            'search_text'             => $searchText,
                            'created_at'              => $entry->created_at,
                            'batch_id'                => $entry->batch_id ?? null,
                            'family_hash'             => $entry->family_hash ?? null,
                            'should_display_on_index' => (bool) ($entry->should_display_on_index ?? 1),
                            'tags'                    => $tags,
                        ],
                    ];

                    if (count($batch) >= $batchSize) {
                        $flushBatch();
                    }
                } catch (\Throwable) {
                    $failed++;
                }
            }
        );

        $flushBatch();

        $elapsed = round(microtime(true) - $startTime, 2);

        $this->newLine(2);
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');

        $this->table(
            ['Result', 'Count'],
            [
                ['Synced',      $synced],
                ['Skipped',     $skipped],
                ['Failed',      $failed],
                ['Total time',  "{$elapsed}s"],
            ]
        );

        if ($failed > 0) {
            $this->components->warn("{$failed} entries failed. Check your embedding provider and API key.");
        }

        if ($dryRun) {
            $this->components->warn('Dry-run complete — nothing was written.');
        }

        $this->newLine();
        return Command::SUCCESS;
    }
    
    /**
     * Check if entry is from telescope-sarto package (should be excluded)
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
