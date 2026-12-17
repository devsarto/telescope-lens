<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\BatchViewService;
use DevSarto\TelescopeLens\Services\EntryQueryService;
use DevSarto\TelescopeLens\Services\FilterBuilder;
use InvalidArgumentException;

class SearchEntriesTool implements Tool
{
    public function __construct(
        private readonly EntryQueryService $queryService,
        private readonly FilterBuilder $filterBuilder,
        private readonly BatchViewService $batchViewService,
    ) {
    }

    public static function definition(): array
    {
        return [
            'name'        => 'search_telescope_entries',
            'description' => 'Search Laravel Telescope entries using natural language or keywords. Supports filtering by user, HTTP status, log level, slow queries, and more. Example: "failed requests for user 2 in the last hour".',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'query'           => ['type' => 'string',  'description' => 'Natural language or keyword search, e.g. "slow DB queries", "500 errors", "failed jobs"'],
                    'type'            => ['type' => 'string',  'description' => 'Filter by entry type: exception, request, job, query, log, command, event, mail, notification, cache, dump, model, gate, redis, view'],
                    'time_range'      => ['type' => 'string',  'description' => 'Time range shorthand: 15m, 1h, 6h, 24h, 7d, 30d'],
                    'user_id'         => ['type' => 'integer', 'description' => 'Filter by authenticated user ID'],
                    'user_email'      => ['type' => 'string',  'description' => 'Filter by authenticated user email'],
                    'status'          => ['type' => 'string',  'description' => 'HTTP response status or job status, e.g. "500", "404", "failed", "pending"'],
                    'method'          => ['type' => 'string',  'description' => 'HTTP method: GET, POST, PUT, PATCH, DELETE'],
                    'level'           => ['type' => 'string',  'description' => 'Log level: debug, info, notice, warning, error, critical, alert, emergency'],
                    'slow'            => ['type' => 'boolean', 'description' => 'When true, only return slow queries/requests'],
                    'exception_class' => ['type' => 'string',  'description' => 'Filter by exception class name, e.g. "QueryException", "ModelNotFoundException"'],
                    'uri_contains'    => ['type' => 'string',  'description' => 'Filter requests whose URI contains this string, e.g. "/api/users"'],
                    'sql_contains'    => ['type' => 'string',  'description' => 'Filter DB queries whose SQL contains this string'],
                    'tag'             => ['type' => 'string',  'description' => 'Filter by a Telescope tag'],
                    'limit'           => ['type' => 'integer', 'description' => 'Max results to return (default 20, max configured by MCP limits)'],
                    'format'          => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['query'],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '') {
            throw new InvalidArgumentException('query is required for search_telescope_entries.');
        }

        $limit = ToolInput::limit($input['limit'] ?? 20, 20);
        $filters = [];

        // Direct filter params the AI can pass explicitly.
        $directFilters = [
            'type', 'user_id', 'user_email', 'status', 'method', 'level',
            'slow', 'exception_class', 'uri_contains', 'sql_contains', 'tag',
            'queue', 'connection',
        ];

        foreach ($directFilters as $key) {
            if (isset($input[$key]) && $input[$key] !== '') {
                $filters[$key] = $key === 'user_id' ? (int) $input[$key] : $input[$key];
            }
        }

        if (! empty($input['time_range'])) {
            $since = $this->filterBuilder->resolveTimeRange((string) $input['time_range']);
            if ($since) {
                $filters['date_range'] = ['from' => $since];
            }
        }

        // The host LLM already parsed intent and provided structured args — no re-parse needed.
        $searchQuery = $query;

        $entries = $this->queryService->fallbackSearch($searchQuery, $filters, $limit);

        // CLI agents often pass a natural-language phrase plus structured
        // filters. If the literal phrase misses, trust validated filters.
        if (empty($entries) && ! empty($filters)) {
            $entries = $this->batchViewService->getRecentEntries($filters, $limit);
        }

        if (empty($entries)) {
            return "No entries found for: \"{$query}\"";
        }

        return EntryText::list($entries, "Search results for: \"{$query}\" ({$limit} max)");
    }
}
