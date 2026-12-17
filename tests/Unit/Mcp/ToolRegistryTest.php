<?php

use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolRegistry;

it('lists each tool once, by a name it answers to', function () {
    $names = array_column(app(ToolRegistry::class)->definitions(), 'name');

    expect($names)->toHaveCount(count(ToolRegistry::TOOLS))
        ->and(array_unique($names))->toHaveCount(count($names));

    foreach (ToolRegistry::TOOLS as $tool) {
        expect(is_subclass_of($tool, Tool::class))->toBeTrue("{$tool} implements Tool");
    }
});

it('refuses a tool it does not have', function () {
    expect(fn () => app(ToolRegistry::class)->handle('drop_tables', []))
        ->toThrow(RuntimeException::class, 'Unknown tool: drop_tables');
});

it('runs every tool once', function () {
    config()->set('telescope-lens.mcp.allow_writes', true);
    $batch = 'smoke-batch';
    $entry = DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory::new()->type('exception')->batchId($batch)->create();
    DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory::new()->type('request')->batchId($batch)->create();
    DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory::new()->type('query')->batchId($batch)->create();
    $issue = lensIssue();

    $inputs = [
        'search_telescope_entries' => ['query' => 'error'],
        'get_telescope_entry'      => ['uuid' => $entry->uuid],
        'get_recent_exceptions'    => ['time_range' => '24h'],
        'list_entry_types'         => [],
        'get_batch'                => ['batch_id' => $batch],
        'get_sequence'             => ['batch_id' => $batch],
        'get_slow_queries'         => ['min_ms' => 1],
        'find_similar_batches'     => ['batch_id' => $batch],
        'list_issues'              => [],
        'get_issue'                => ['id' => $issue->id],
        'update_issue_status'      => ['id' => $issue->id, 'status' => 'resolved'],
        'write_failing_test'       => ['id' => $issue->id],
    ];
    $registry = app(ToolRegistry::class);

    expect(array_keys($inputs))->toEqualCanonicalizing(array_column($registry->definitions(), 'name'));
    foreach ($inputs as $name => $input) {
        expect($registry->handle($name, $input))->toBeString()->not->toBeEmpty();
    }
    expect($registry->handle('get_telescope_entry', ['uuid' => $entry->uuid]))->toContain($entry->uuid)
        ->and($registry->handle('list_entry_types', []))->toContain('exception')
        ->and($registry->handle('get_recent_exceptions', []))->toContain($entry->uuid);
});
