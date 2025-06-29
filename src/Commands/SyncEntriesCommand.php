<?php

namespace ShehabEltawel\TelescopeAI\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use ShehabEltawel\TelescopeAI\Services\Embedder;
use ShehabEltawel\TelescopeAI\Services\QdrantService;

class SyncEntriesCommand extends Command
{
    protected $signature = 'telescope-ai:sync-entries';
    protected $description = 'Backfill Telescope entries to Qdrant, handle duplicates.';

    public function handle(): int
    {
        $embedder = app(Embedder::class);
        $qdrant = app(QdrantService::class);
        $total = 0;
        DB::table('telescope_entries')->orderBy('id')->chunk(1000, function ($entries) use ($embedder, $qdrant, &$total) {
            $batch = [];
            foreach ($entries as $entry) {
                $vector = $embedder->embedEntry($entry);
                $payload = [
                    'type' => $entry->type,
                    'content' => is_string($entry->content) ? $entry->content : json_encode($entry->content ?? []),
                    'created_at' => $entry->created_at,
                ];
                $batch[] = [
                    'uuid' => $entry->uuid,
                    'vector' => $vector,
                    'payload' => $payload,
                ];
            }
            if (method_exists($qdrant, 'upsertBatch')) {
                $qdrant->upsertBatch($batch);
            }
            $total += count($batch);
            $this->info('Processed batch of ' . count($batch));
        });
        $this->info("Total processed: $total");
        return 0;
    }
}
