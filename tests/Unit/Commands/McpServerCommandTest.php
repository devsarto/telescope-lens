<?php

use DevSarto\TelescopeLens\Commands\McpServerCommand;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('mcp health-check command succeeds when telescope tables are readable', function () {
    $exit = Artisan::call('telescope-lens:mcp-server', ['--health-check' => true]);

    expect($exit)->toBe(0);
    expect(Artisan::output())->toContain('MCP readiness checks');
});

it('tools/call rejects unsupported format', function () {
    $command = app(McpServerCommand::class);

    $method = new ReflectionMethod($command, 'handleToolCall');
    $method->setAccessible(true);

    expect(fn () => $method->invoke($command, [
        'name' => 'list_entry_types',
        'arguments' => ['format' => 'xml'],
    ]))->toThrow(InvalidArgumentException::class, 'format must be "text" or "json"');
});

it('search_telescope_entries requires query argument', function () {
    $command = app(McpServerCommand::class);

    $method = new ReflectionMethod($command, 'handleToolCall');
    $method->setAccessible(true);

    expect(fn () => $method->invoke($command, [
        'name' => 'search_telescope_entries',
        'arguments' => [],
    ]))->toThrow(InvalidArgumentException::class, 'query is required');
});

it('truncateResponse enforces max response size', function () {
    config()->set('telescope-lens.mcp.max_response_chars', 500);

    $command = app(McpServerCommand::class);
    $method  = new ReflectionMethod($command, 'truncateResponse');
    $method->setAccessible(true);

    $result = $method->invoke($command, str_repeat('a', 600));

    expect($result)->toContain('[truncated]');
});

it('get_batch requires batch_id argument', function () {
    $command = app(McpServerCommand::class);
    $method  = new ReflectionMethod($command, 'handleToolCall');
    $method->setAccessible(true);

    expect(fn () => $method->invoke($command, [
        'name'      => 'get_batch',
        'arguments' => [],
    ]))->toThrow(InvalidArgumentException::class, 'batch_id is required');
});

it('get_sequence requires batch_id argument', function () {
    $command = app(McpServerCommand::class);
    $method  = new ReflectionMethod($command, 'handleToolCall');
    $method->setAccessible(true);

    expect(fn () => $method->invoke($command, [
        'name'      => 'get_sequence',
        'arguments' => [],
    ]))->toThrow(InvalidArgumentException::class, 'batch_id is required');
});

it('find_similar_batches requires batch_id argument', function () {
    $command = app(McpServerCommand::class);
    $method  = new ReflectionMethod($command, 'handleToolCall');
    $method->setAccessible(true);

    expect(fn () => $method->invoke($command, [
        'name'      => 'find_similar_batches',
        'arguments' => [],
    ]))->toThrow(InvalidArgumentException::class, 'batch_id is required');
});

it('get_sequence returns timeline text for a known batch', function () {
    $batchId = 'batch-seq-test';
    TelescopeEntryFactory::new()->type('request')->batchId($batchId)->create();
    TelescopeEntryFactory::new()->type('query')->batchId($batchId)->create();

    $command = app(McpServerCommand::class);
    $method  = new ReflectionMethod($command, 'handleToolCall');
    $method->setAccessible(true);

    $result = $method->invoke($command, [
        'name'      => 'get_sequence',
        'arguments' => ['batch_id' => $batchId],
    ]);

    $text = $result['content'][0]['text'];
    expect($text)->toContain($batchId)
        ->toContain('Total entries: 2');
});

it('get_slow_queries returns no entries message when none exist', function () {
    $command = app(McpServerCommand::class);
    $method  = new ReflectionMethod($command, 'handleToolCall');
    $method->setAccessible(true);

    $result = $method->invoke($command, [
        'name'      => 'get_slow_queries',
        'arguments' => [],
    ]);

    expect($result['content'][0]['text'])->toContain('No slow queries found');
});

it('tools/list returns all expected tool names', function () {
    $command = app(McpServerCommand::class);
    $method  = new ReflectionMethod($command, 'handleToolsList');
    $method->setAccessible(true);

    $result = $method->invoke($command);
    $names  = array_column($result['tools'], 'name');

    expect($names)->toContain('search_telescope_entries')
        ->toContain('get_telescope_entry')
        ->toContain('get_recent_exceptions')
        ->toContain('list_entry_types')
        ->toContain('get_batch')
        ->toContain('get_sequence')
        ->toContain('get_slow_queries')
        ->toContain('find_similar_batches');
});

it('search_telescope_entries falls back to validated filters for natural-language CLI prompts', function () {
    $job = TelescopeEntryFactory::new()
        ->type('job')
        ->content(['status' => 'failed', 'displayName' => 'App\\Jobs\\SendReceipt'])
        ->withUser(1)
        ->create();
    TelescopeEntryFactory::new()
        ->type('job')
        ->content(['status' => 'pending', 'displayName' => 'App\\Jobs\\SendReceipt'])
        ->withUser(1)
        ->create();

    $command = app(McpServerCommand::class);
    $method  = new ReflectionMethod($command, 'handleToolCall');
    $method->setAccessible(true);

    $result = $method->invoke($command, [
        'name'      => 'search_telescope_entries',
        'arguments' => [
            'query' => 'latest failed jobs for user id 1 except auth requests',
            'type' => 'job',
            'user_id' => 1,
            'status' => 'failed',
        ],
    ]);

    $text = $result['content'][0]['text'];
    expect($text)->toContain($job->uuid)
        ->toContain('failed')
        ->not->toContain('pending');
});

it('find_similar_batches uses stored search_text and correct vector search arguments', function () {
    $sourceBatch = 'mcp-source-batch';
    $targetBatch = 'mcp-target-batch';
    TelescopeEntryFactory::new()->type('request')->batchId($sourceBatch)->create();
    TelescopeEntryFactory::new()->type('request')->batchId($targetBatch)->create();

    DB::connection('testing')
        ->table('telescope_entries')
        ->where('batch_id', $sourceBatch)
        ->update(['search_text' => 'source canonical search text']);

    $vector = [0.1, 0.2, 0.3];
    $embedder = Mockery::mock(\DevSarto\TelescopeLens\Services\Embedder::class);
    $embedder->shouldReceive('embed')
        ->once()
        ->with('source canonical search text')
        ->andReturn($vector);
    app()->instance(\DevSarto\TelescopeLens\Services\Embedder::class, $embedder);

    $vectorStore = Mockery::mock(\DevSarto\TelescopeLens\Contracts\VectorStore::class);
    $vectorStore->shouldReceive('search')
        ->once()
        ->with($vector, [], [], 6)
        ->andReturn([$sourceBatch, $targetBatch]);
    app()->instance(\DevSarto\TelescopeLens\Contracts\VectorStore::class, $vectorStore);

    $command = app(McpServerCommand::class);
    $method = new ReflectionMethod($command, 'handleToolCall');
    $method->setAccessible(true);

    $result = $method->invoke($command, [
        'name' => 'find_similar_batches',
        'arguments' => ['batch_id' => $sourceBatch, 'limit' => 5],
    ]);

    expect($result['content'][0]['text'])->toContain($targetBatch)
        ->not->toContain('[1] Batch: ' . $sourceBatch);
});

// ── Issue tools ─────────────────────────────────────────────────────────────

function callMcpTool(string $name, array $arguments = []): string
{
    $command = app(McpServerCommand::class);
    $method  = new ReflectionMethod($command, 'handleToolCall');

    return $method->invoke($command, ['name' => $name, 'arguments' => $arguments])['content'][0]['text'];
}

it('lists the issue tools and reports the package version', function () {
    $command = app(McpServerCommand::class);

    $names = array_column((new ReflectionMethod($command, 'handleToolsList'))->invoke($command)['tools'], 'name');
    expect($names)->toContain('list_issues')->toContain('get_issue')->toContain('update_issue_status');

    $info = (new ReflectionMethod($command, 'handleInitialize'))->invoke($command, []);
    expect($info['serverInfo']['version'])->toBe(DevSarto\TelescopeLens\TelescopeLens::VERSION);
});

it('list_issues shows open issues with counts and location', function () {
    lensIssue(['message' => 'Card was declined', 'occurrences' => 12]);
    lensIssue(['status' => 'resolved', 'exception_class' => 'App\\Exceptions\\OldBug']);

    $text = callMcpTool('list_issues');

    expect($text)->toContain('1 unresolved, 1 resolved')
        ->toContain('App\\Exceptions\\PaymentFailed: Card was declined')
        ->toContain('POST /checkout')
        ->toContain('12 events')
        ->not->toContain('OldBug');

    expect(callMcpTool('list_issues', ['status' => 'resolved']))->toContain('OldBug');
    expect(fn () => callMcpTool('list_issues', ['status' => 'nope']))->toThrow(InvalidArgumentException::class);
});

it('get_issue returns the stack, code and occurrences of an issue', function () {
    $issue = lensIssue(['sample' => json_encode([
        'frames'       => [['file' => 'app/Services/PaymentService.php', 'line' => 145, 'in_app' => true, 'symbol' => 'App\\Services\\PaymentService@charge']],
        'frames_total' => 31,
        'line_preview' => [144 => '$gateway->charge($order);', 145 => 'throw new PaymentFailed();'],
        'request'      => ['action' => 'CheckoutController@store'],
    ])]);
    DB::connection('testing')->table('telescope_lens_issue_events')->insert([
        'issue_id' => $issue->id, 'entry_uuid' => 'uuid-1', 'batch_id' => 'batch-1', 'user_key' => '7',
        'culprit' => 'POST /checkout', 'message' => 'Card was declined', 'occurred_at' => now()->toDateTimeString(),
    ]);

    $text = callMcpTool('get_issue', ['id' => $issue->id]);

    expect($text)->toContain("Issue #{$issue->id} [unresolved]")
        ->toContain('Thrown at: app/Services/PaymentService.php:145')
        ->toContain('>   145 | throw new PaymentFailed();')
        ->toContain('* app/Services/PaymentService.php:145  App\\Services\\PaymentService@charge')
        ->toContain('Action: CheckoutController@store')
        ->toContain('user 7');

    expect(callMcpTool('get_issue', ['id' => 99999]))->toContain('not found');
    expect(fn () => callMcpTool('get_issue', []))->toThrow(InvalidArgumentException::class);
});

it('update_issue_status resolves an issue and records that it came from MCP', function () {
    config()->set('telescope-lens.mcp.allow_writes', true);
    $issue = lensIssue();

    expect(callMcpTool('update_issue_status', ['id' => $issue->id, 'status' => 'resolved']))->toContain('is now resolved');

    $row = lensIssues()->where('id', $issue->id)->first();
    expect($row->status)->toBe('resolved');
    expect($row->resolved_by)->toBe('mcp');

    expect(fn () => callMcpTool('update_issue_status', ['id' => $issue->id, 'status' => 'deleted']))
        ->toThrow(InvalidArgumentException::class);
});

it('update_issue_status is refused unless MCP writes are switched on', function () {
    // Off is the default: an assistant may read issues, not change their state.
    $issue = lensIssue();

    expect(fn () => callMcpTool('update_issue_status', ['id' => $issue->id, 'status' => 'resolved']))
        ->toThrow(RuntimeException::class, 'allow_writes');
    expect(lensIssues()->where('id', $issue->id)->value('status'))->toBe('unresolved');

    // Reading still works.
    expect(callMcpTool('list_issues'))->toContain('1 unresolved');
});
