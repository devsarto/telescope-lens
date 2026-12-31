<?php

use DevSarto\TelescopeLens\Commands\McpServerCommand;
use DevSarto\TelescopeLens\Mcp\ToolRegistry;

/*
 * The MCP server as a client runs it: its own process, JSON-RPC on stdin and stdout.
 */

/**
 * @param  list<string>  $writes  Sent one after the other, with a pause between them.
 * @return list<array|null>       The answers, one per line of output.
 */
function mcpSession(array $writes): array
{
    $root    = dirname(__DIR__, 3);
    $process = proc_open([PHP_BINARY, $root . '/vendor/bin/testbench', 'telescope-lens:mcp-server'],
        [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, $root,
        ['TELESCOPE_ENABLED' => 'false'] + getenv());

    foreach ($writes as $i => $write) {
        if ($i > 0) {
            usleep(150_000);
        }
        fwrite($pipes[0], $write);
        fflush($pipes[0]);
        if ($i === 0) {
            usleep(1_000_000); // the server has started and read this one
        }
    }
    fclose($pipes[0]);

    stream_set_timeout($pipes[1], 20);
    $output = stream_get_contents($pipes[1]);
    proc_close($process);

    return array_map(fn (string $line) => json_decode($line, true), explode("\n", trim($output)));
}

it('answers a ping, a message sent in two parts, two at once, and one with no newline', function () {
    $answers = mcpSession([
        '{"jsonrpc":"2.0","id":1,"method":"ping"}' . "\n",
        '{"jsonrpc":"2.0","id":2,"met',
        'hod":"tools/list"}' . "\n" . '{"jsonrpc":"2.0","method":"notifications/initialized"}' . "\n" . '{"jsonrpc":"2.0","id":3,"method":"nope"}' . "\n",
        '{"jsonrpc":"2.0","id":4,"method":"initialize"}',
    ]);

    expect(array_column($answers, 'id'))->toBe([1, 2, 3, 4])
        ->and($answers[0]['result'])->toBe([])
        ->and($answers[1]['result']['tools'])->not->toBeEmpty()
        ->and($answers[2]['error']['code'])->toBe(-32601)
        ->and($answers[3]['result']['serverInfo']['name'])->toBe('telescope-lens');
})->skipOnWindows();

it('cuts a long answer without breaking a character', function () {
    config(['telescope-lens.mcp.max_response_chars' => 501]);
    $cut = (fn (string $text) => $this->truncateResponse($text))
        ->call(new McpServerCommand(app(ToolRegistry::class)), str_repeat('خ', 400));

    expect(json_encode($cut))->not->toBeFalse()->and($cut)->toContain('[truncated]');
});
