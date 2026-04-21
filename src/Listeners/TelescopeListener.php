<?php

namespace DevSarto\TelescopeSarto\Listeners;

use DevSarto\TelescopeSarto\Services\Embedder;
use DevSarto\TelescopeSarto\Services\QdrantService;
use DevSarto\TelescopeSarto\Traits\GeneratesSearchText;
use DevSarto\TelescopeSarto\Traits\UsesTelescopeDatabase;

class TelescopeListener
{
    use GeneratesSearchText, UsesTelescopeDatabase;
    
    protected Embedder $embedder;
    protected QdrantService $qdrant;

    /**
     * @param Embedder $embedder
     * @param QdrantService $qdrant
     */
    public function __construct(Embedder $embedder, QdrantService $qdrant)
    {
        $this->embedder = $embedder;
        $this->qdrant = $qdrant;
    }

    /**
     * Handle a batch of Telescope entries.
     *
     * @param array $entries
     * @return void
     */
    public function handle(array $entries): void
    {
        // Filter out telescope-sarto package entries
        $entries = array_filter($entries, fn($entry) => !$this->isTelescopeSartoEntry($entry));
        
        if (empty($entries)) {
            return;
        }
        
        $batch = array_map(function ($entry) {
            $searchText = $this->generateSearchText($entry);

            $this->telescopeQuery()
                ->where('uuid', $entry->uuid)
                ->update(['search_text' => $searchText]);

            $tags = \Illuminate\Support\Facades\DB::connection($this->getTelescopeConnection())
                ->table('telescope_entries_tags')
                ->where('entry_uuid', $entry->uuid)
                ->pluck('tag')
                ->toArray();

            return [
                'uuid'   => $entry->uuid,
                'vector' => $this->embedder->embed($searchText),
                'payload' => [
                    'type'                    => $entry->type,
                    'content'                 => $searchText,
                    'search_text'             => $searchText,
                    'created_at'              => is_object($entry->created_at)
                        ? $entry->created_at->toDateTimeString()
                        : $entry->created_at,
                    'batch_id'                => $entry->batch_id ?? null,
                    'family_hash'             => $entry->family_hash ?? null,
                    'should_display_on_index' => (bool) ($entry->should_display_on_index ?? 1),
                    'tags'                    => $tags,
                ],
            ];
        }, $entries);

        foreach (array_chunk($batch, 1000) as $chunk) {
            $this->qdrant->upsertBatch($chunk);
        }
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
    
    // Using GeneratesSearchText trait for the generateSearchText method
}