<?php

namespace DevSarto\TelescopeLens\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use DevSarto\TelescopeLens\Dtos\BatchContext;
use DevSarto\TelescopeLens\Services\BatchViewService;
use DevSarto\TelescopeLens\Services\EntryQueryService;
use DevSarto\TelescopeLens\Services\FilterBuilder;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\Issues\IssueRepository;
use DevSarto\TelescopeLens\TelescopeLens;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/**
 * Telescope Lens MCP Server
 *
 * Implements the Model Context Protocol (JSON-RPC 2.0 over stdio) so AI assistants
 * can query Telescope entries as tools.
 *
 * Correct stdio invocation in MCP clients:
 *   command: "php"
 *   args: ["artisan", "telescope-lens:mcp-server"]
 *   cwd: "/path/to/your/laravel/app"
 */
class McpServerCommand extends Command
{
    use UsesTelescopeDatabase;

    protected $signature = 'telescope-lens:mcp-server
                            {--health-check : Validate MCP runtime and exit}';
    protected $description = 'Start the Telescope Lens MCP server (stdio JSON-RPC 2.0 for AI assistants).';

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
        ],
        [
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
                    'format'          => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
            ],
        ],
        [
            'name'        => 'list_entry_types',
            'description' => 'List all Telescope entry types present in the database along with their counts.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'format' => ['type' => 'string', 'description' => 'Response format: "text" (default) or "json"'],
                ],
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
                    'format'   => ['type' => 'string', 'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['batch_id'],
            ],
        ],
        [
            'name'        => 'get_sequence',
            'description' => 'Return the full chronological timeline of a request lifecycle (all entries for a batch_id ordered by sequence), including per-entry delta_ms from request start, N+1 query detection, slow query flags, and a summary of total DB time.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'batch_id' => ['type' => 'string', 'description' => 'The batch_id to inspect'],
                    'limit'    => ['type' => 'integer', 'description' => 'Max entries to return (default 100)'],
                    'format'   => ['type' => 'string', 'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['batch_id'],
            ],
        ],
        [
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
        ],
        [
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
        ],
        [
            'name'        => 'list_issues',
            'description' => 'List issues: exceptions grouped by root cause, with occurrence and affected-user counts and a status (unresolved, resolved, ignored). Start here to see what is broken in the application right now. Unlike get_recent_exceptions, issues are kept after Telescope prunes its entries.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'status' => ['type' => 'string',  'description' => 'unresolved (default), resolved, ignored or all'],
                    'search' => ['type' => 'string',  'description' => 'Match exception class, message, route / job, or file'],
                    'sort'   => ['type' => 'string',  'description' => 'last_seen (default), first_seen, occurrences or users'],
                    'limit'  => ['type' => 'integer', 'description' => 'Max results (default 20)'],
                    'format' => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
            ],
        ],
        [
            'name'        => 'get_issue',
            'description' => 'Get one issue by id: message, where it is thrown, stack trace with application frames marked, the code around the throw site, counts, releases, hourly trend and recent occurrences. Each occurrence has a batch_id you can pass to get_batch or get_sequence to see the full request.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id'     => ['type' => 'integer', 'description' => 'Issue id, from list_issues'],
                    'format' => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['id'],
            ],
        ],
        [
            'name'        => 'update_issue_status',
            'description' => 'Mark an issue resolved (after the fix is in place), ignored (expected noise — stops alerts), or unresolved. A resolved issue reopens by itself and alerts as a regression if the exception happens again.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id'     => ['type' => 'integer', 'description' => 'Issue id, from list_issues'],
                    'status' => ['type' => 'string',  'description' => 'resolved, ignored or unresolved'],
                    'format' => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['id', 'status'],
            ],
        ],
    ];

    public function __construct(
        private readonly EntryQueryService $queryService,
        private readonly FilterBuilder     $filterBuilder,
        private readonly BatchViewService  $batchViewService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if ((bool) $this->option('health-check')) {
            return $this->runHealthCheck();
        }

        // Suppress stray stdout (deprecation notices, package boot output) that would corrupt the JSON-RPC stream.
        ob_start(static fn () => '');

        $this->laravel['config']->set('app.debug', false);

        if ((bool) config('telescope-lens.mcp.stderr_banner', true)) {
            $this->writeStderr('telescope-lens MCP server started (stdio)');
        }

        // Non-blocking so stream_select can detect EOF vs idle without hanging.
        stream_set_blocking(STDIN, false);

        while (true) {
            $read  = [STDIN];
            $write = $except = null;

            // Wait up to 30 s for data; loop again on timeout so the process stays alive during idle periods.
            $ready = @stream_select($read, $write, $except, 30);

            if ($ready === false) {
                break; // select error — unrecoverable
            }

            if ($ready === 0) {
                continue; // idle timeout, keep waiting
            }

            $line = fgets(STDIN);

            if ($line === false) {
                if (feof(STDIN)) {
                    break; // client closed the pipe
                }
                continue; // transient non-blocking empty read
            }

            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $request = json_decode($line, true);
            if (! is_array($request)) {
                $this->sendError(null, -32700, 'Parse error');
                continue;
            }

            [$ok, $id, $method, $params, $errorCode, $errorMessage] = $this->validateRequest($request);
            if (! $ok) {
                $this->sendError($id, $errorCode, $errorMessage);
                continue;
            }

            $isNotification = str_starts_with($method, 'notifications/');

            try {
                $result = $this->dispatchMethod($method, $params);

                if (! $isNotification) {
                    $this->sendResult($id, $result ?? new \stdClass());
                }
            } catch (InvalidArgumentException $e) {
                if (! $isNotification) {
                    $this->sendError($id, -32602, $e->getMessage());
                }
            } catch (Throwable $e) {
                if (! $isNotification) {
                    $code = in_array($e->getCode(), [-32601, -32603], true) ? (int) $e->getCode() : -32603;
                    $this->sendError($id, $code, $e->getMessage());
                }
            }
        }

        return Command::SUCCESS;
    }

    private function runHealthCheck(): int
    {
        $phpOk = version_compare(PHP_VERSION, '8.1.0', '>=');
        $rows  = [];
        $ok    = true;

        $rows[] = ['PHP >= 8.1', $phpOk ? 'OK' : 'FAIL', PHP_VERSION];
        if (! $phpOk) {
            $ok = false;
        }

        $rows[] = ['Laravel', 'OK', app()->version()];
        $rows[] = ['Telescope DB connection', 'OK', (string) $this->getTelescopeConnection()];

        try {
            $hasEntriesTable = DB::connection($this->getTelescopeConnection())
                ->getSchemaBuilder()
                ->hasTable('telescope_entries');
            $rows[] = ['telescope_entries table', $hasEntriesTable ? 'OK' : 'FAIL', $hasEntriesTable ? 'found' : 'missing'];
            if (! $hasEntriesTable) {
                $ok = false;
            }
        } catch (Throwable $e) {
            $rows[] = ['telescope_entries table', 'FAIL', $e->getMessage()];
            $ok = false;
        }

        try {
            $count = $this->telescopeQuery()->count();
            $rows[] = ['Read telescope_entries', 'OK', "count={$count}"];
        } catch (Throwable $e) {
            $rows[] = ['Read telescope_entries', 'FAIL', $e->getMessage()];
            $ok = false;
        }

        $this->line('MCP readiness checks');
        $this->table(['Check', 'Status', 'Details'], $rows);

        if ($ok) {
            $this->info('MCP server is ready.');
            return Command::SUCCESS;
        }

        $this->error('MCP server health check failed.');
        return Command::FAILURE;
    }

    // ────────────────────────────────────────────────────────────────────────
    // MCP protocol handlers
    // ────────────────────────────────────────────────────────────────────────

    private function validateRequest(array $request): array
    {
        $id = $request['id'] ?? null;

        if (($request['jsonrpc'] ?? null) !== '2.0') {
            return [false, $id, '', [], -32600, 'Invalid Request: jsonrpc must be "2.0".'];
        }

        $method = $request['method'] ?? null;
        if (! is_string($method) || $method === '') {
            return [false, $id, '', [], -32600, 'Invalid Request: method is required.'];
        }

        $params = $request['params'] ?? [];
        if ($params !== null && ! is_array($params)) {
            return [false, $id, $method, [], -32600, 'Invalid Request: params must be an object.'];
        }

        if (str_starts_with($method, 'notifications/')) {
            return [true, null, $method, is_array($params) ? $params : [], 0, ''];
        }

        return [true, $id, $method, is_array($params) ? $params : [], 0, ''];
    }

    private function dispatchMethod(string $method, array $params): ?array
    {
        return match ($method) {
            'initialize' => $this->handleInitialize($params),
            'tools/list' => $this->handleToolsList(),
            'tools/call' => $this->handleToolCall($params),
            'notifications/initialized' => null,
            default => throw new RuntimeException("Method not found: {$method}", -32601),
        };
    }

    private function handleInitialize(array $params): array
    {
        return [
            'protocolVersion' => '2024-11-05',
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => [
                'name' => 'telescope-lens',
                'version' => TelescopeLens::VERSION,
            ],
        ];
    }

    private function handleToolsList(): array
    {
        return ['tools' => self::TOOLS];
    }

    private function handleToolCall(array $params): array
    {
        $name = $params['name'] ?? '';
        if (! is_string($name) || $name === '') {
            throw new InvalidArgumentException('name is required for tools/call.');
        }

        $this->reconnectDb();

        $input = $params['arguments'] ?? [];
        if (! is_array($input)) {
            throw new InvalidArgumentException('arguments must be an object.');
        }

        $format = strtolower((string) ($input['format'] ?? 'text'));
        if (! in_array($format, ['text', 'json'], true)) {
            throw new InvalidArgumentException('format must be "text" or "json".');
        }

        $text = match ($name) {
            'search_telescope_entries' => $this->toolSearch($input),
            'get_telescope_entry'      => $this->toolGetEntry($input),
            'get_recent_exceptions'    => $this->toolRecentExceptions($input),
            'list_entry_types'         => $this->toolListTypes(),
            'get_batch'                => $this->toolGetBatch($input),
            'get_sequence'             => $this->toolGetSequence($input),
            'get_slow_queries'         => $this->toolGetSlowQueries($input),
            'find_similar_batches'     => $this->toolFindSimilarBatches($input),
            'list_issues'              => $this->toolListIssues($input),
            'get_issue'                => $this->toolGetIssue($input),
            'update_issue_status'      => $this->toolUpdateIssueStatus($input),
            default => throw new RuntimeException("Unknown tool: {$name}", -32601),
        };

        $payloadText = $format === 'json'
            ? json_encode(
                ['tool' => $name, 'ok' => true, 'text' => $text],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            )
            : $text;

        return [
            'content' => [
                ['type' => 'text', 'text' => $this->truncateResponse((string) $payloadText)],
            ],
        ];
    }

    // ────────────────────────────────────────────────────────────────────────
    // Tool implementations
    // ────────────────────────────────────────────────────────────────────────

    private function toolSearch(array $input): string
    {
        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '') {
            throw new InvalidArgumentException('query is required for search_telescope_entries.');
        }

        $limit = $this->resolveLimit($input['limit'] ?? 20, 20);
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

        return $this->formatEntriesAsText($entries, "Search results for: \"{$query}\" ({$limit} max)");
    }

    private function toolGetEntry(array $input): string
    {
        $uuid = trim((string) ($input['uuid'] ?? ''));
        if ($uuid === '') {
            throw new InvalidArgumentException('uuid is required for get_telescope_entry.');
        }
        if (strlen($uuid) > 36 || !\Illuminate\Support\Str::isUuid($uuid)) {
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

    private function toolRecentExceptions(array $input): string
    {
        $limit = $this->resolveLimit($input['limit'] ?? 20, 20);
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
        $batchId = $this->resolveValidatedBatchId($input, 'get_batch');

        $limit = $this->resolveLimit($input['limit'] ?? 50, 50);
        $entries = $this->batchViewService->getRecentEntries(['batch_id' => $batchId], $limit);

        if (empty($entries)) {
            return "No entries found for batch_id: {$batchId}";
        }

        return $this->formatEntriesAsText($entries, "Batch {$batchId} ({$limit} max)");
    }

    private function toolGetSequence(array $input): string
    {
        $batchId = $this->resolveValidatedBatchId($input, 'get_sequence');

        $limit  = $this->resolveLimit($input['limit'] ?? 100, 100);
        $result = $this->batchViewService->buildSequence(BatchContext::fromIds($batchId), $limit);

        if ($result === null) {
            return "No entries found for batch_id: {$batchId}";
        }

        $summary = $result['summary'] ?? [];
        $lines = [
            "Sequence for batch: {$batchId}",
            str_repeat('─', 60),
            sprintf(
                'Total entries: %d | Duration: %sms | DB queries: %d | DB time: %sms | Slow: %d | N+1: %d',
                $result['total'],
                $result['duration_ms'] ?? 0,
                $summary['total_queries'] ?? 0,
                $summary['total_db_ms'] ?? 0,
                $summary['slow_count'] ?? 0,
                $summary['n_plus_one'] ?? 0,
            ),
            '',
        ];

        foreach ($result['entries'] as $i => $e) {
            $n       = $i + 1;
            $type    = strtoupper($e['type'] ?? '?');
            $uuid    = $e['uuid'] ?? '';
            $delta   = $e['delta_ms'] ?? 0;
            $flags   = [];
            if (!empty($e['is_slow']))      $flags[] = 'SLOW';
            if (!empty($e['is_n_plus_one'])) $flags[] = 'N+1(' . ($e['duplicate_count'] ?? '') . ')';
            $flagStr = $flags ? ' [' . implode(' ', $flags) . ']' : '';

            $summary_line = $this->summariseEntry($e);

            $lines[] = "[{$n}] +{$delta}ms  {$type}{$flagStr}";
            $lines[] = "     UUID: {$uuid}";
            if ($summary_line) {
                $lines[] = "     {$summary_line}";
            }
            $lines[] = '';
        }

        if ($result['truncated'] ?? false) {
            $lines[] = "[truncated at {$limit} entries]";
        }

        return implode("\n", $lines);
    }

    private function toolGetSlowQueries(array $input): string
    {
        $limit  = $this->resolveLimit($input['limit'] ?? 20, 20);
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

        return $this->formatEntriesAsText($entries, "Slow queries ({$limit} max)");
    }

    private function toolFindSimilarBatches(array $input): string
    {
        $batchId = $this->resolveValidatedBatchId($input, 'find_similar_batches');

        $limit = $this->resolveLimit($input['limit'] ?? 5, 5);

        // Resolve the batch's root entry to get its search_text for embedding
        $rootEntries = $this->batchViewService->getRecentEntries(['batch_id' => $batchId], 1);
        if (empty($rootEntries)) {
            return "Batch not found: {$batchId}";
        }

        $vectorStore = app(\DevSarto\TelescopeLens\Contracts\VectorStore::class);
        $embedder    = app(\DevSarto\TelescopeLens\Services\Embedder::class);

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
                $summary = $this->summariseEntry($e);
                $lines[] = "[{$n}] Batch: {$similarBatchId}";
                $lines[] = "     {$e['created_at']}  {$e['type']}  {$summary}";
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    // ────────────────────────────────────────────────────────────────────────
    // Helpers
    // ────────────────────────────────────────────────────────────────────────

    // ── Issues ──────────────────────────────────────────────────────────────

    private function issues(): IssueRepository
    {
        if (! config('telescope-lens.issues.enabled', true)) {
            throw new RuntimeException('Issue tracking is disabled in this application (telescope-lens.issues.enabled).');
        }

        return app(IssueRepository::class);
    }

    private function resolveIssueId(array $input, string $tool): int
    {
        $id = $input['id'] ?? null;

        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            throw new InvalidArgumentException("id (a positive integer) is required for {$tool}.");
        }

        return (int) $id;
    }

    private function toolListIssues(array $input): string
    {
        $status = strtolower((string) ($input['status'] ?? IssueRecorder::STATUS_UNRESOLVED));
        if (! in_array($status, [...IssueRecorder::STATUSES, 'all'], true)) {
            throw new InvalidArgumentException('status must be unresolved, resolved, ignored or all.');
        }

        $result = $this->issues()->list([
            'status'   => $status,
            'q'        => (string) ($input['search'] ?? ''),
            'sort'     => (string) ($input['sort'] ?? 'last_seen'),
            'per_page' => $this->resolveLimit($input['limit'] ?? 20, 20),
        ]);

        $counts = $result['counts'];
        $lines  = [sprintf(
            'Issues — %d unresolved, %d resolved, %d ignored. Showing %d of %d (%s).',
            $counts['unresolved'] ?? 0, $counts['resolved'] ?? 0, $counts['ignored'] ?? 0,
            count($result['issues']), $result['total'], $status
        )];

        if ($result['issues'] === []) {
            $lines[] = $status === 'unresolved' ? 'No open issues.' : 'No issues match.';
        }

        foreach ($result['issues'] as $issue) {
            $flag    = $issue['is_regression'] ? ' REGRESSION' : ($issue['is_new'] ? ' NEW' : '');
            $lines[] = '';
            $lines[] = sprintf('#%d [%s%s] %s: %s', $issue['id'], $issue['status'], $flag, $issue['exception_class'], mb_substr((string) $issue['message'], 0, 200));
            $lines[] = sprintf(
                '   %s%s — %d events, %d users, last seen %s, first seen %s',
                $issue['culprit'] ? $issue['culprit'] . ' · ' : '',
                $issue['file'] ? $issue['file'] . ':' . $issue['line'] : 'unknown location',
                $issue['occurrences'], $issue['users_affected'], $issue['last_seen_at'], $issue['first_seen_at']
            );
        }

        return implode("\n", $lines);
    }

    private function toolGetIssue(array $input): string
    {
        $id    = $this->resolveIssueId($input, 'get_issue');
        $issue = $this->issues()->find($id);

        if ($issue === null) {
            return "Issue #{$id} not found.";
        }

        $sample = $issue['sample'] ?? [];
        $lines  = [
            sprintf('Issue #%d [%s] — %s', $issue['id'], $issue['status'], $issue['exception_class']),
            'Message: ' . $issue['message'],
            'Environment: ' . $issue['environment'],
            sprintf('Occurrences: %d · Users affected: %d · Regressions: %d', $issue['occurrences'], $issue['users_affected'], $issue['regressions'] ?? 0),
            sprintf('First seen: %s%s', $issue['first_seen_at'], $issue['first_release'] ? " (release {$issue['first_release']})" : ''),
            sprintf('Last seen:  %s%s', $issue['last_seen_at'], $issue['last_release'] ? " (release {$issue['last_release']})" : ''),
        ];

        if ($issue['culprit']) {
            $lines[] = 'While: ' . $issue['culprit'];
        }
        $throw = $sample['frames'][0] ?? null;
        if ($issue['file']) {
            $inVendor = $throw && empty($throw['in_app']) && ($throw['file'] ?? null) !== $issue['file'];
            $lines[]  = ($inVendor ? 'In application code: ' : 'Thrown at: ') . $issue['file'] . ':' . $issue['line'];
            if ($inVendor) {
                $lines[] = 'Thrown at: ' . $throw['file'] . ':' . ($throw['line'] ?? '?');
            }
        }
        if (! empty($sample['request']['action'])) {
            $lines[] = 'Action: ' . $sample['request']['action'];
        }

        $lines[] = 'Last 24h by hour (oldest → now): ' . implode(' ', $issue['hourly'] ?? []);

        if (! empty($sample['line_preview'])) {
            $lines[] = '';
            $lines[] = 'Code:';
            foreach ($sample['line_preview'] as $n => $code) {
                $lines[] = sprintf('%s %5d | %s', (int) $n === (int) ($throw['line'] ?? $issue['line']) ? '>' : ' ', $n, $code);
            }
        }

        if (! empty($sample['frames'])) {
            $lines[] = '';
            $lines[] = sprintf('Stack trace (%d of %d frames; * = application code):', count($sample['frames']), $sample['frames_total'] ?? count($sample['frames']));
            foreach ($sample['frames'] as $frame) {
                $lines[] = sprintf(
                    ' %s %s:%s%s',
                    ! empty($frame['in_app']) ? '*' : ' ',
                    $frame['file'] ?? '?', $frame['line'] ?? '?',
                    ! empty($frame['symbol']) ? '  ' . $frame['symbol'] : ''
                );
            }
        }

        if (! empty($issue['events'])) {
            $lines[] = '';
            $lines[] = 'Recent occurrences:';
            foreach (array_slice($issue['events'], 0, 10) as $event) {
                $lines[] = sprintf(
                    ' - %s%s%s%s',
                    $event['occurred_at'],
                    $event['culprit'] ? ' · ' . $event['culprit'] : '',
                    $event['user_id'] ? ' · user ' . $event['user_id'] : '',
                    $event['in_telescope'] && $event['batch_id'] ? ' · batch_id ' . $event['batch_id'] : ' · (pruned from Telescope)'
                );
            }
        }

        if (! empty($issue['ai_analysis'])) {
            $lines[] = '';
            $lines[] = 'Stored AI analysis (' . $issue['ai_analysed_at'] . '):';
            $lines[] = $issue['ai_analysis'];
        }

        return implode("\n", $lines);
    }

    private function toolUpdateIssueStatus(array $input): string
    {
        if (! config('telescope-lens.mcp.allow_writes', false)) {
            throw new RuntimeException('Changing issues over MCP is disabled (telescope-lens.mcp.allow_writes).');
        }

        $id     = $this->resolveIssueId($input, 'update_issue_status');
        $status = strtolower((string) ($input['status'] ?? ''));

        if (! in_array($status, IssueRecorder::STATUSES, true)) {
            throw new InvalidArgumentException('status must be resolved, ignored or unresolved.');
        }

        $issue = $this->issues()->setStatus($id, $status, 'mcp');

        return $issue === null
            ? "Issue #{$id} not found."
            : "Issue #{$id} ({$issue['exception_class']}) is now {$issue['status']}.";
    }

    private function resolveLimit(mixed $value, int $default): int
    {
        $max = max(1, (int) config('telescope-lens.mcp.max_results', 100));

        if ($value === null || $value === '') {
            return min($default, $max);
        }

        $int = (int) $value;
        if ($int < 1) {
            throw new InvalidArgumentException('limit must be >= 1.');
        }

        return min($int, $max);
    }

    private function truncateResponse(string $text): string
    {
        $maxChars = max(500, (int) config('telescope-lens.mcp.max_response_chars', 50000));
        if (strlen($text) <= $maxChars) {
            return $text;
        }

        return substr($text, 0, $maxChars) . "\n\n[truncated]";
    }

    private function formatEntriesAsText(array $entries, string $header): string
    {
        $lines = [$header, str_repeat('─', 60), ''];

        foreach ($entries as $i => $e) {
            $n = $i + 1;
            $type = strtoupper($e['type'] ?? '?');
            $created = $e['created_at'] ?? '';
            $uuid = $e['uuid'] ?? '';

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
            'exception' => ($content['class'] ?? '') . ': ' . substr($content['message'] ?? '', 0, 120),
            'request' => ($content['method'] ?? '') . ' ' . ($content['uri'] ?? '') . '  ->  ' . ($content['response_status'] ?? ''),
            'query' => substr($content['sql'] ?? '', 0, 120) . '  (' . ($content['time'] ?? '?') . 'ms)',
            'log' => '[' . strtoupper($content['level'] ?? '?') . '] ' . substr($content['message'] ?? '', 0, 120),
            'job' => ($content['status'] ?? '') . '  ' . ($content['displayName'] ?? $content['jobName'] ?? ''),
            'command' => ($content['command'] ?? '') . '  exit:' . ($content['exit_code'] ?? '?'),
            'mail' => 'To: ' . implode(', ', array_column($content['to'] ?? [], 'address')) . '  Subject: ' . ($content['subject'] ?? ''),
            'notification' => ($content['notifiable'] ?? '') . '  ' . ($content['notification'] ?? ''),
            default => '',
        };
    }

    private function resolveValidatedBatchId(array $input, string $toolName): string
    {
        $batchId = trim((string) ($input['batch_id'] ?? ''));
        if ($batchId === '') {
            throw new InvalidArgumentException("batch_id is required for {$toolName}.");
        }
        if (strlen($batchId) > 100) {
            throw new InvalidArgumentException('batch_id must not exceed 100 characters.');
        }
        return $batchId;
    }

    /** Ensure the DB connection is alive — silently reconnects after MySQL idle timeout. */
    private function reconnectDb(): void
    {
        try {
            DB::connection($this->getTelescopeConnection())->getPdo();
        } catch (Throwable) {
            DB::reconnect($this->getTelescopeConnection());
        }
    }

    private function sendResult(mixed $id, array $result): void
    {
        $this->writeLine(json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ]));
    }

    private function sendError(mixed $id, int $code, string $message): void
    {
        $this->writeLine(json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ]));
    }

    private function writeLine(string $json): void
    {
        fwrite(STDOUT, $json . "\n");
    }

    private function writeStderr(string $line): void
    {
        fwrite(STDERR, $line . "\n");
    }
}
