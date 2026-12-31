<?php

namespace DevSarto\TelescopeLens\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Telescope\Telescope;
use RuntimeException;
use Throwable;
use DevSarto\TelescopeLens\Mcp\ToolRegistry;
use DevSarto\TelescopeLens\Support\Text;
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
 *   args: ["/path/to/your/laravel/app/artisan", "telescope-lens:mcp-server"]
 */
class McpServerCommand extends Command
{
    use UsesTelescopeDatabase;

    protected $signature = 'telescope-lens:mcp-server
                            {--health-check : Validate MCP runtime and exit}';
    protected $description = 'Start the Telescope Lens MCP server (stdio JSON-RPC 2.0 for AI assistants).';

    public function __construct(private readonly ToolRegistry $tools)
    {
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

        // A tool call's own queries are not the application's work.
        Telescope::stopRecording();

        $buffer = '';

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

            // A message ends at its newline, which can arrive in a later read than its start.
            $buffer .= (string) fread(STDIN, 65536);

            while (($end = strpos($buffer, "\n")) !== false) {
                $this->handleMessage(substr($buffer, 0, $end));
                $buffer = substr($buffer, $end + 1);
            }

            if (feof(STDIN)) {
                $this->handleMessage($buffer); // the last message may have no newline
                break; // client closed the pipe
            }
        }

        return Command::SUCCESS;
    }

    /** One line of the client's: a JSON-RPC request or notification. */
    private function handleMessage(string $line): void
    {
        $line = trim($line);
        if ($line === '') {
            return;
        }

        $request = json_decode($line, true);
        if (! is_array($request)) {
            $this->sendError(null, -32700, 'Parse error');

            return;
        }

        [$ok, $id, $method, $params, $errorCode, $errorMessage] = $this->validateRequest($request);
        if (! $ok) {
            $this->sendError($id, $errorCode, $errorMessage);

            return;
        }

        $isNotification = str_starts_with($method, 'notifications/');

        try {
            $result = $this->dispatchMethod($method, $params);

            if (! $isNotification) {
                $this->sendResult($id, $result);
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

    private function dispatchMethod(string $method, array $params): array|\stdClass
    {
        return match ($method) {
            'initialize' => $this->handleInitialize($params),
            'tools/list' => $this->handleToolsList(),
            'tools/call' => $this->handleToolCall($params),
            'ping', 'notifications/initialized', 'notifications/cancelled' => new \stdClass(),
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
        return ['tools' => $this->tools->definitions()];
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

        $text = $this->tools->handle($name, $input);

        $payloadText = $format === 'json'
            ? json_encode(
                ['tool' => $name, 'ok' => true, 'text' => $text],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            )
            : $text;

        return [
            'content' => [
                ['type' => 'text', 'text' => $this->truncateResponse((string) $payloadText)],
            ],
        ];
    }

    private function truncateResponse(string $text): string
    {
        $maxChars = max(500, (int) config('telescope-lens.mcp.max_response_chars', 50000));
        if (strlen($text) <= $maxChars) {
            return $text;
        }

        return Text::cut($text, $maxChars) . "\n\n[truncated]";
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

    private function sendResult(mixed $id, array|\stdClass $result): void
    {
        $this->send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ]);
    }

    private function sendError(mixed $id, int $code, string $message): void
    {
        $this->send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ]);
    }

    /** One message, always on one line and never empty: stored text can hold bytes that are not UTF-8. */
    private function send(array $message): void
    {
        fwrite(STDOUT, json_encode($message, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
    }

    private function writeStderr(string $line): void
    {
        fwrite(STDERR, $line . "\n");
    }
}
