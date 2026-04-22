<?php

namespace DevSarto\TelescopeSarto\Commands;

use Illuminate\Console\Command;
use DevSarto\TelescopeSarto\Services\EntryQueryService;
use DevSarto\TelescopeSarto\Services\QueryProcessorService;
use DevSarto\TelescopeSarto\Traits\UsesTelescopeDatabase;

/**
 * Telescope Sarto MCP Server
 *
 * Implements the Model Context Protocol (JSON-RPC 2.0 over stdio) so AI assistants
 * (Claude Desktop, Cursor, Copilot, etc.) can query Telescope entries as tools.
 *
 * Add to your claude_desktop_config.json:
 *   {
 *     "mcpServers": {
 *       "telescope": {
 *         "command": "php",
 *         "args": ["artisan", "telescope-sarto:mcp-server"],
 *         "cwd": "/path/to/your/laravel/app"
 *       }
 *     }
 *   }
 *
 * Available tools:
 *   - search_telescope_entries   — semantic / keyword search across all entries
 *   - get_telescope_entry        — fetch a single entry by UUID
 *   - get_recent_exceptions      — latest exceptions, optionally filtered by class
 *   - list_entry_types           — all entry types with their counts
 *   - get_batch                  — all entries belonging to a batch_id
 */
class McpServerCommand extends Command
{
    use UsesTelescopeDatabase;
    protected $signature   = 'telescope-sarto:mcp-server';
    protected $description = 'Start the Telescope Sarto MCP server (stdio JSON-RPC 2.0 for AI assistants).';

    // Tools exposed to AI assistants
    private const TOOLS = [
        [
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
                    'status'          => ['type' => 'string',  'description' => 'HTTP response status code, e.g. "500", "404", "200"'],
                    'method'          => ['type' => 'string',  'description' => 'HTTP method: GET, POST, PUT, PATCH, DELETE'],
                    'level'           => ['type' => 'string',  'description' => 'Log level: debug, info, notice, warning, error, critical, alert, emergency'],
                    'slow'            => ['type' => 'boolean', 'description' => 'When true, only return slow queries/requests'],
                    'exception_class' => ['type' => 'string',  'description' => 'Filter by exception class name, e.g. "QueryException", "ModelNotFoundException"'],
                    'uri_contains'    => ['type' => 'string',  'description' => 'Filter requests whose URI contains this string, e.g. "/api/users"'],
                    'sql_contains'    => ['type' => 'string',  'description' => 'Filter DB queries whose SQL contains this string'],
                    'tag'             => ['type' => 'string',  'description' => 'Filter by a Telescope tag'],
                    'limit'           => ['type' => 'integer', 'description' => 'Max results to return (default 20, max 100)'],
                ],
                'required' => ['query'],
            ],
        ],
        [
            'name'        => 'get_telescope_entry',
            'description' => 'Fetch the full details of a single Telescope entry by its UUID.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'uuid' => ['type' => 'string', 'description' => 'The UUID of the entry to retrieve'],
                ],
                'required' => ['uuid'],
            ],
        ],
        [
            'name'        => 'get_recent_exceptions',
            'description' => 'Get the most recent exception entries recorded by Telescope, optionally filtered by exception class or user.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'exception_class' => ['type' => 'string',  'description' => 'Filter by exception class name, e.g. "QueryException"'],
                    'user_id'         => ['type' => 'integer', 'description' => 'Filter exceptions triggered by this user ID'],
                    'time_range'      => ['type' => 'string',  'description' => 'Time range shorthand: 15m, 1h, 6h, 24h, 7d, 30d'],
                    'limit'           => ['type' => 'integer', 'description' => 'Max results (default 20)'],
                ],
            ],
        ],
        [
            'name'        => 'list_entry_types',
            'description' => 'List all Telescope entry types present in the database along with their counts.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [],
            ],
        ],
        [
            'name'        => 'get_batch',
            'description' => 'Retrieve all Telescope entries that share the same batch_id (everything that happened during one HTTP request or job execution — the full request lifecycle).',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'batch_id' => ['type' => 'string', 'description' => 'The batch_id to fetch'],
                    'limit'    => ['type' => 'integer', 'description' => 'Max results (default 50)'],
                ],
                'required' => ['batch_id'],
            ],
        ],
    ];

    public function __construct(
        private EntryQueryService    $queryService,
        private QueryProcessorService $queryProcessor,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        // MCP uses stdio — disable all Laravel output buffering
        $this->laravel['config']->set('app.debug', false);

        while (($line = fgets(STDIN)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $request = json_decode($line, true);
            if (! is_array($request)) {
                $this->sendError(null, -32700, 'Parse error');
                continue;
            }

            $id     = $request['id'] ?? null;
            $method = $request['method'] ?? '';

            try {
                $result = match ($method) {
                    'initialize'        => $this->handleInitialize($request['params'] ?? []),
                    'tools/list'        => $this->handleToolsList(),
                    'tools/call'        => $this->handleToolCall($request['params'] ?? []),
                    'notifications/initialized' => null, // fire-and-forget, no response
                    default             => throw new \RuntimeException("Method not found: {$method}", -32601),
                };

                if ($result !== null) {
                    $this->sendResult($id, $result);
                }
            } catch (\Throwable $e) {
                $code = $e->getCode() ?: -32603;
                $this->sendError($id, (int) $code, $e->getMessage());
            }
        }

        return Command::SUCCESS;
    }

    // ────────────────────────────────────────────────────────────────────────
    // MCP protocol handlers
    // ────────────────────────────────────────────────────────────────────────

    private function handleInitialize(array $params): array
    {
        return [
            'protocolVersion' => '2024-11-05',
            'capabilities'    => ['tools' => ['listChanged' => false]],
            'serverInfo'      => [
                'name'    => 'telescope-sarto',
                'version' => '1.0.0',
            ],
        ];
    }

    private function handleToolsList(): array
    {
        return ['tools' => self::TOOLS];
    }

    private function handleToolCall(array $params): array
    {
        $name  = $params['name'] ?? '';
        $input = $params['arguments'] ?? [];

        $content = match ($name) {
            'search_telescope_entries' => $this->toolSearch($input),
            'get_telescope_entry'      => $this->toolGetEntry($input),
            'get_recent_exceptions'    => $this->toolRecentExceptions($input),
            'list_entry_types'         => $this->toolListTypes(),
            'get_batch'                => $this->toolGetBatch($input),
            default                    => throw new \RuntimeException("Unknown tool: {$name}", -32601),
        };

        return [
            'content' => [
                ['type' => 'text', 'text' => $content],
            ],
        ];
    }

    // ────────────────────────────────────────────────────────────────────────
    // Tool implementations
    // ────────────────────────────────────────────────────────────────────────

    private function toolSearch(array $input): string
    {
        $query  = $input['query'] ?? '';
        $limit  = min((int) ($input['limit'] ?? 20), 100);
        $filters = [];

        // Direct filter params the AI can pass explicitly
        $directFilters = ['type', 'user_id', 'user_email', 'status', 'method', 'level',
                          'slow', 'exception_class', 'uri_contains', 'sql_contains', 'tag'];

        foreach ($directFilters as $key) {
            if (isset($input[$key]) && $input[$key] !== '') {
                $filters[$key] = $key === 'user_id' ? (int) $input[$key] : $input[$key];
            }
        }

        if (! empty($input['time_range'])) {
            $since = $this->queryService->resolveTimeRange($input['time_range']);
            if ($since) {
                $filters['date_range'] = ['from' => $since];
            }
        }

        // Use QueryProcessorService for LLM-enhanced search when available
        try {
            $processed = $this->queryProcessor->process($query);
            if (! empty($processed['filters'])) {
                // LLM-extracted filters only fill gaps — explicit params from AI take priority
                $filters = array_merge($processed['filters'], $filters);
            }
            $searchQuery = $processed['cleaned_query'] ?? $query;
        } catch (\Throwable) {
            $searchQuery = $query;
        }

        $entries = $this->queryService->fallbackSearch($searchQuery, $filters, $limit);

        if (empty($entries)) {
            return "No entries found for: \"{$query}\"";
        }

        return $this->formatEntriesAsText($entries, "Search results for: \"{$query}\" ({$limit} max)");
    }

    private function toolGetEntry(array $input): string
    {
        $uuid = $input['uuid'] ?? '';
        if (! $uuid) {
            return 'Error: uuid is required.';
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

    private function toolRecentExceptions(array $input): string
    {
        $limit   = min((int) ($input['limit'] ?? 20), 100);
        $filters = ['type' => 'exception'];

        if (! empty($input['exception_class'])) {
            $filters['exception_class'] = $input['exception_class'];
        }
        if (! empty($input['user_id'])) {
            $filters['user_id'] = (int) $input['user_id'];
        }
        if (! empty($input['time_range'])) {
            $since = $this->queryService->resolveTimeRange($input['time_range']);
            if ($since) {
                $filters['date_range'] = ['from' => $since];
            }
        }

        $entries = $this->queryService->getRecentEntries($filters, $limit);

        if (empty($entries)) {
            return 'No exceptions found.';
        }

        return $this->formatEntriesAsText($entries, "Recent exceptions ({$limit} max)");
    }

    private function toolListTypes(): string
    {
        /** @var \Illuminate\Database\Query\Builder $q */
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

    private function toolGetBatch(array $input): string
    {
        $batchId = $input['batch_id'] ?? '';
        if (! $batchId) {
            return 'Error: batch_id is required.';
        }

        $limit   = min((int) ($input['limit'] ?? 50), 200);
        $entries = $this->queryService->getRecentEntries(['batch_id' => $batchId], $limit);

        if (empty($entries)) {
            return "No entries found for batch_id: {$batchId}";
        }

        return $this->formatEntriesAsText($entries, "Batch {$batchId} ({$limit} max)");
    }

    // ────────────────────────────────────────────────────────────────────────
    // Helpers
    // ────────────────────────────────────────────────────────────────────────

    private function formatEntriesAsText(array $entries, string $header): string
    {
        $lines = [$header, str_repeat('─', 60), ''];

        foreach ($entries as $i => $e) {
            $n       = $i + 1;
            $type    = strtoupper($e['type'] ?? '?');
            $created = $e['created_at'] ?? '';
            $uuid    = $e['uuid'] ?? '';

            $summary = $this->summariseEntry($e);

            $lines[] = "[{$n}] {$type}  {$created}";
            $lines[] = "    UUID: {$uuid}";
            if ($summary) {
                $lines[] = "    {$summary}";
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    private function summariseEntry(array $e): string
    {
        $content = $e['content'] ?? [];
        if (is_string($content)) {
            $content = json_decode($content, true) ?? [];
        }

        return match ($e['type'] ?? '') {
            'exception'    => ($content['class'] ?? '') . ': ' . substr($content['message'] ?? '', 0, 120),
            'request'      => ($content['method'] ?? '') . ' ' . ($content['uri'] ?? '') . '  →  ' . ($content['response_status'] ?? ''),
            'query'        => substr($content['sql'] ?? '', 0, 120) . '  (' . ($content['time'] ?? '?') . 'ms)',
            'log'          => '[' . strtoupper($content['level'] ?? '?') . '] ' . substr($content['message'] ?? '', 0, 120),
            'job'          => ($content['status'] ?? '') . '  ' . ($content['displayName'] ?? $content['jobName'] ?? ''),
            'command'      => ($content['command'] ?? '') . '  exit:' . ($content['exit_code'] ?? '?'),
            'mail'         => 'To: ' . implode(', ', array_column($content['to'] ?? [], 'address')) . '  Subject: ' . ($content['subject'] ?? ''),
            'notification' => ($content['notifiable'] ?? '') . '  ' . ($content['notification'] ?? ''),
            default        => '',
        };
    }

    private function sendResult(mixed $id, array $result): void
    {
        $this->writeLine(json_encode([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => $result,
        ]));
    }

    private function sendError(mixed $id, int $code, string $message): void
    {
        $this->writeLine(json_encode([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => ['code' => $code, 'message' => $message],
        ]));
    }

    private function writeLine(string $json): void
    {
        fwrite(STDOUT, $json . "\n");
    }
}
