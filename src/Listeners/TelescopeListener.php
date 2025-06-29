<?php

namespace ShehabEltawel\TelescopeAI\Listeners;

use ShehabEltawel\TelescopeAI\Services\Embedder;
use ShehabEltawel\TelescopeAI\Services\QdrantService;

class TelescopeListener
{
    public function __construct(
        protected Embedder $embedder,
        protected QdrantService $qdrant
    ) {}

    public function handle(array $entries): void
    {
        $batch = array_map(function ($entry) {
            return [
                'uuid' => $entry->uuid,
                'vector' => $this->embedder->embedEntry($entry),
                'payload' => [
                    'type' => $entry->type,
                    'content' => json_encode($entry->content ?? []),
                    'created_at' => $entry->created_at->toDateTimeString(),
                ]
            ];
        }, $entries);

        // Process in chunks of 1000
        foreach (array_chunk($batch, 1000) as $chunk) {
            $this->qdrant->upsertBatch($chunk);
        }
    }
}