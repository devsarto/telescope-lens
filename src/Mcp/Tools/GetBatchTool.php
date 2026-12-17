<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\BatchViewService;

class GetBatchTool implements Tool
{
    public function __construct(
        private readonly BatchViewService $batchViewService,
    ) {
    }

    public static function definition(): array
    {
        return [
            'name'        => 'get_batch',
            'description' => 'Retrieve all Telescope entries that share the same batch_id (everything that happened during one HTTP request or job execution — the full request lifecycle).',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'batch_id' => ['type' => 'string', 'description' => 'The batch_id to fetch'],
                    'limit'    => ['type' => 'integer', 'description' => 'Max results (default 50)'],
                    'format'   => ['type' => 'string', 'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['batch_id'],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $batchId = ToolInput::batchId($input, 'get_batch');

        $limit = ToolInput::limit($input['limit'] ?? 50, 50);
        $entries = $this->batchViewService->getRecentEntries(['batch_id' => $batchId], $limit);

        if (empty($entries)) {
            return "No entries found for batch_id: {$batchId}";
        }

        return EntryText::list($entries, "Batch {$batchId} ({$limit} max)");
    }
}
