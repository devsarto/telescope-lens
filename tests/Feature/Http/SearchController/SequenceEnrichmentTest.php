<?php

use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;

beforeEach(function () {
    $this->batchId = 'seq-fields-' . uniqid();
});

it('includes memory_kb on entries that carry a memory field', function () {
    // Telescope stores memory in MB — we expect KB in the response
    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/items', 'memory' => 12.5])
        ->create();

    $response = $this->getJson('/telescope-sarto/sequence?batch_id=' . $this->batchId);

    $response->assertStatus(200);
    $entry = $response->json('entries.0');
    expect($entry)->toHaveKey('memory_kb');
    expect($entry['memory_kb'])->toBe((int) round(12.5 * 1024));
});

it('returns null memory_kb when no memory field present', function () {
    TelescopeEntryFactory::new()
        ->type('query')
        ->batchId($this->batchId)
        ->content(['sql' => 'SELECT 1', 'time' => 1])
        ->create();

    $response = $this->getJson('/telescope-sarto/sequence?batch_id=' . $this->batchId);

    $entry = $response->json('entries.0');
    expect($entry['memory_kb'])->toBeNull();
});

it('includes peak_memory_kb in summary equal to the highest entry memory', function () {
    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/items', 'memory' => 8.0])
        ->create();

    TelescopeEntryFactory::new()
        ->type('job')
        ->batchId($this->batchId)
        ->content(['displayName' => 'SendEmail', 'memory' => 32.0])
        ->create();

    $response = $this->getJson('/telescope-sarto/sequence?batch_id=' . $this->batchId);

    $peakKb = $response->json('summary.peak_memory_kb');
    expect($peakKb)->toBe((int) round(32.0 * 1024));
});

it('includes type_counts in summary with a count per entry type', function () {
    TelescopeEntryFactory::new()->type('request')->batchId($this->batchId)->create();
    TelescopeEntryFactory::new()->type('query')->batchId($this->batchId)->content(['sql' => 'SELECT 1', 'time' => 1])->create();
    TelescopeEntryFactory::new()->type('query')->batchId($this->batchId)->content(['sql' => 'SELECT 2', 'time' => 2])->create();
    TelescopeEntryFactory::new()->type('log')->batchId($this->batchId)->content(['level' => 'info', 'message' => 'ok'])->create();

    $response = $this->getJson('/telescope-sarto/sequence?batch_id=' . $this->batchId);

    $typeCounts = $response->json('summary.type_counts');
    expect($typeCounts)->toBeArray();
    expect($typeCounts['request'])->toBe(1);
    expect($typeCounts['query'])->toBe(2);
    expect($typeCounts['log'])->toBe(1);
});

it('includes traceparent field on entries that carry trace_id', function () {
    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/trace', 'trace_id' => '00-abc123-01'])
        ->create();

    $response = $this->getJson('/telescope-sarto/sequence?batch_id=' . $this->batchId);

    $entry = $response->json('entries.0');
    expect($entry['traceparent'])->toBe('00-abc123-01');
});
