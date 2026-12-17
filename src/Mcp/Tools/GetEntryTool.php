<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Services\EntryQueryService;
use Illuminate\Support\Str;
use InvalidArgumentException;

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
        $uuid = trim((string) ($input['uuid'] ?? ''));
        if ($uuid === '') {
            throw new InvalidArgumentException('uuid is required for get_telescope_entry.');
        }
        if (strlen($uuid) > 36 || !Str::isUuid($uuid)) {
            throw new InvalidArgumentException('uuid must be a valid UUID (e.g. 550e8400-e29b-41d4-a716-446655440000).');
        }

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

        $lines[] = '';
        $lines[] = '── Content ─────────────────────────────────────';

        $content = is_array($e['content'] ?? null)
            ? json_encode($e['content'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            : (string) ($e['content'] ?? '(empty)');

        $lines[] = $content;

        return implode("\n", $lines);
    }
}
