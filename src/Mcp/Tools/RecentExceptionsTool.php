<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\BatchViewService;
use DevSarto\TelescopeLens\Services\FilterBuilder;

class RecentExceptionsTool implements Tool
{
    public function __construct(
        private readonly FilterBuilder $filterBuilder,
        private readonly BatchViewService $batchViewService,
    ) {
    }

    public static function definition(): array
    {
        return [
            'name'        => 'get_recent_exceptions',
            'description' => 'Get the most recent exception entries recorded by Telescope, optionally filtered by exception class or user.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'exception_class' => ['type' => 'string',  'description' => 'Filter by exception class name, e.g. "QueryException"'],
                    'user_id'         => ['type' => 'integer', 'description' => 'Filter exceptions triggered by this user ID'],
                    'time_range'      => ['type' => 'string',  'description' => 'Time range shorthand: 15m, 1h, 6h, 24h, 7d, 30d'],
                    'limit'           => ['type' => 'integer', 'description' => 'Max results (default 20)'],
                    'format'          => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $limit = ToolInput::limit($input['limit'] ?? 20, 20);
        $filters = ['type' => 'exception'];

        if (! empty($input['exception_class'])) {
            $filters['exception_class'] = (string) $input['exception_class'];
        }
        if (! empty($input['user_id'])) {
            $filters['user_id'] = (int) $input['user_id'];
        }
        if (! empty($input['time_range'])) {
            $since = $this->filterBuilder->resolveTimeRange((string) $input['time_range']);
            if ($since) {
                $filters['date_range'] = ['from' => $since];
            }
        }

        $entries = $this->batchViewService->getRecentEntries($filters, $limit);

        if (empty($entries)) {
            return 'No exceptions found.';
        }

        return EntryText::list($entries, "Recent exceptions ({$limit} max)");
    }
}
