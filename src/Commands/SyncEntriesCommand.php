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
    protected $signature = 'telescope-sarto:sync-entries {--dry-run : Preview entries without syncing to Qdrant}';
    protected $description = 'Backfill Telescope entries to Qdrant, handle duplicates.';

    /**
     * Execute the sync-entries command.
     *
     * @return int
     */
    public function handle(): int
    {
        $embedder = app(Embedder::class);
        $qdrant = app(QdrantService::class);
        $total = 0;
        $this->telescopeQuery()->orderBy('sequence')->chunk(100 , function ($entries) use ($embedder, $qdrant, &$total) {
            // Filter out telescope-sarto package entries
            $entries = $entries->filter(fn($entry) => !$this->isTelescopeSartoEntry($entry));
            
            if ($entries->isEmpty()) {
                return;
            }
            
            $batch = [];
            foreach ($entries as $entry) {
                $searchText = $this->generateSearchText($entry);
              
                if (!$this->option('dry-run')) {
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

                $payload = [
                    'type'                    => $entry->type,
                    'content'                 => $searchText,
                    'search_text'             => $searchText,
                    'created_at'              => $entry->created_at,
                    'batch_id'                => $entry->batch_id ?? null,
                    'family_hash'             => $entry->family_hash ?? null,
                    'should_display_on_index' => (bool) ($entry->should_display_on_index ?? 1),
                    'tags'                    => $tags,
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
