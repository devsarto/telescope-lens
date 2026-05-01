<?php

use DevSarto\TelescopeSarto\Commands\McpServerCommand;
use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('mcp health-check command succeeds when telescope tables are readable', function () {
    $exit = Artisan::call('telescope-sarto:mcp-server', ['--health-check' => true]);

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
    config()->set('telescope-sarto.mcp.max_response_chars', 500);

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
    $embedder = Mockery::mock(\DevSarto\TelescopeSarto\Services\Embedder::class);
    $embedder->shouldReceive('embed')
        ->once()
        ->with('source canonical search text')
        ->andReturn($vector);
    app()->instance(\DevSarto\TelescopeSarto\Services\Embedder::class, $embedder);

    $vectorStore = Mockery::mock(\DevSarto\TelescopeSarto\Contracts\VectorStore::class);
    $vectorStore->shouldReceive('search')
        ->once()
        ->with($vector, [], [], 6)
        ->andReturn([$sourceBatch, $targetBatch]);
    app()->instance(\DevSarto\TelescopeSarto\Contracts\VectorStore::class, $vectorStore);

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
