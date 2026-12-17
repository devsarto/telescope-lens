<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\BatchViewService;
use DevSarto\TelescopeLens\Services\FilterBuilder;

class SlowQueriesTool implements Tool
{
    public function __construct(
        private readonly FilterBuilder $filterBuilder,
        private readonly BatchViewService $batchViewService,
    ) {
    }

    public static function definition(): array
    {
        return [
            'name'        => 'get_slow_queries',
            'description' => 'Return the slowest database queries recorded by Telescope, optionally filtered by time range or minimum duration. Useful for performance investigations.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'time_range'  => ['type' => 'string',  'description' => 'Time range shorthand: 15m, 1h, 6h, 24h, 7d, 30d'],
                    'min_ms'      => ['type' => 'integer', 'description' => 'Only return queries slower than this many milliseconds (default 0 = slow-flagged only)'],
                    'limit'       => ['type' => 'integer', 'description' => 'Max results (default 20)'],
                    'format'      => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $limit  = ToolInput::limit($input['limit'] ?? 20, 20);
        $minMs  = max(0, (int) ($input['min_ms'] ?? 0));

        $filters = ['type' => 'query'];

        if ($minMs === 0) {
            // Default: slow-flagged only (Telescope marks queries over its threshold)
            $filters['slow'] = true;
        }

        if (! empty($input['time_range'])) {
            $since = $this->filterBuilder->resolveTimeRange((string) $input['time_range']);
            if ($since) {
                $filters['date_range'] = ['from' => $since];
            }
        }

        $entries = $this->batchViewService->getRecentEntries($filters, $limit);

        // If caller passed min_ms, post-filter by actual duration
        if ($minMs > 0 && ! empty($entries)) {
            $entries = array_values(array_filter($entries, function (array $e) use ($minMs) {
                $content = is_array($e['content'] ?? null) ? $e['content'] : (json_decode($e['content'] ?? '{}', true) ?? []);
                return ((float) ($content['time'] ?? 0)) >= $minMs;
            }));
        }

        if (empty($entries)) {
            return 'No slow queries found.';
        }

        return EntryText::list($entries, "Slow queries ({$limit} max)");
    }
}
