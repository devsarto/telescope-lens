<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\BatchViewService;
use DevSarto\TelescopeLens\Services\Embedder;

class FindSimilarBatchesTool implements Tool
{
    public function __construct(
        private readonly BatchViewService $batchViewService,
    ) {
    }

    public static function definition(): array
    {
        return [
            'name'        => 'find_similar_batches',
            'description' => 'Find request batches that are semantically similar to a given batch_id. Requires the AI/vector search feature to be enabled. Useful for finding recurring patterns, repeated errors, or related slow requests.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'batch_id'  => ['type' => 'string',  'description' => 'The batch_id to find similar batches for'],
                    'limit'     => ['type' => 'integer', 'description' => 'Max results (default 5)'],
                    'format'    => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['batch_id'],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $batchId = ToolInput::batchId($input, 'find_similar_batches');

        $limit = ToolInput::limit($input['limit'] ?? 5, 5);

        // Resolve the batch's root entry to get its search_text for embedding
        $rootEntries = $this->batchViewService->getRecentEntries(['batch_id' => $batchId], 1);
        if (empty($rootEntries)) {
            return "Batch not found: {$batchId}";
        }

        $vectorStore = app(VectorStore::class);
        $embedder    = app(Embedder::class);

        // Build search text from the batch's primary entry
        $root    = $rootEntries[0];
        $content = is_array($root['content'] ?? null) ? $root['content'] : (json_decode($root['content'] ?? '{}', true) ?? []);
        $searchText = $this->batchViewService->batchSearchText($batchId);

        if ($searchText === '') {
            // Fall back to the entry's type+uri as a proxy search
            $searchText = ($root['type'] ?? '') . ' ' . ($content['uri'] ?? '') . ' ' . ($content['class'] ?? '');
        }

        try {
            $vector    = $embedder->embed($searchText);
            $batchIds  = $vectorStore->search($vector, [], [], $limit + 1);
            // Exclude the source batch
            $batchIds  = array_values(array_filter($batchIds, fn ($id) => $id !== $batchId));
            $batchIds  = array_slice($batchIds, 0, $limit);
        } catch (\Throwable $e) {
            return 'Vector search is not available. Enable and sync the AI feature to use find_similar_batches.';
        }

        if (empty($batchIds)) {
            return "No similar batches found for: {$batchId}";
        }

        // Fetch the root entry of each similar batch for context
        $lines = ["Similar batches to {$batchId}:", str_repeat('─', 60), ''];
        foreach ($batchIds as $i => $similarBatchId) {
            $n    = $i + 1;
            $rows = $this->batchViewService->getRecentEntries(['batch_id' => $similarBatchId], 1);
            if (empty($rows)) {
                $lines[] = "[{$n}] Batch: {$similarBatchId} (details unavailable)";
            } else {
                $e       = $rows[0];
                $summary = EntryText::summary($e);
                $lines[] = "[{$n}] Batch: {$similarBatchId}";
                $lines[] = "     {$e['created_at']}  {$e['type']}  {$summary}";
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }
}
