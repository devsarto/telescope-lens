<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\EntryQueryService;

class GetEntryTool implements Tool
{
    public function __construct(
        private readonly EntryQueryService $queryService,
    ) {
    }

    public static function definition(): array
    {
        return [
            'name'        => 'get_telescope_entry',
            'description' => 'Fetch the full details of a single Telescope entry by its UUID.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'uuid'   => ['type' => 'string', 'description' => 'The UUID of the entry to retrieve'],
                    'format' => ['type' => 'string', 'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['uuid'],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $uuid = ToolInput::uuid($input, 'uuid', 'get_telescope_entry');

        $entries = $this->queryService->fetchEntriesWithDetails([$uuid], 1);
        if (empty($entries)) {
            return "No entry found with UUID: {$uuid}";
        }

        $e = $entries[0];
        $lines = [
            "UUID:    {$e['uuid']}",
            "Type:    {$e['type']}",
            "Created: {$e['created_at']}",
        ];

        if (! empty($e['batch_id'])) {
            $lines[] = "Batch:   {$e['batch_id']}";
        }

        if (($e['type'] ?? null) === 'job' && is_array($e['content'] ?? null)) {
            array_push($lines, ...EntryText::jobRun($e['content'], $e['batch_id'] ?? null));
        }

        $lines[] = '';
        $lines[] = '── Content ─────────────────────────────────────';

        $content = is_array($e['content'] ?? null)
            ? json_encode($e['content'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            : (string) ($e['content'] ?? '(empty)');

        $lines[] = $content;

        return implode("\n", $lines);
    }
}
