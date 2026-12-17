<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

class ListEntryTypesTool implements Tool
{
    use UsesTelescopeDatabase;

    public static function definition(): array
    {
        return [
            'name'        => 'list_entry_types',
            'description' => 'List all Telescope entry types present in the database along with their counts.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'format' => ['type' => 'string', 'description' => 'Response format: "text" (default) or "json"'],
                ],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $rows = $this->telescopeQuery()
            ->selectRaw('type, COUNT(*) as count')
            ->groupBy('type')
            ->orderByRaw('COUNT(*) DESC')
            ->get();

        if ($rows->isEmpty()) {
            return 'No entries in Telescope.';
        }

        $lines = ['Entry types in Telescope:', ''];
        foreach ($rows as $row) {
            $lines[] = sprintf('  %-20s %d', $row->type, $row->count);
        }

        return implode("\n", $lines);
    }
}
