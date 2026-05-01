<?php

use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;

beforeEach(function () {
    $this->batchId = 'explain-test-' . uniqid();
});

it('returns 404 for an unknown batch_id', function () {
    $response = $this->getJson('/telescope-sarto/batches/nonexistent-batch-xyz/explain');

    $response->assertStatus(404);
    $response->assertJson(['error' => 'Batch not found']);
});

it('returns explain structure for a valid batch', function () {
    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/orders', 'response_status' => 200, 'duration' => 120])
        ->create();

    $response = $this->getJson("/telescope-sarto/batches/{$this->batchId}/explain");

    $response->assertStatus(200);
    $response->assertJsonStructure([
        'batch_id',
        'primary_type',
        'primary_summary',
        'duration_ms',
        'entries_count',
        'performance' => ['total_queries', 'total_db_ms', 'slow_queries', 'n_plus_one_groups', 'duplicate_groups'],
        'issues',
    ]);
    expect($response->json('batch_id'))->toBe($this->batchId);
    expect($response->json('primary_type'))->toBe('request');
    expect($response->json('entries_count'))->toBe(1);
});

it('includes ok issue when no problems detected', function () {
    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/fast', 'response_status' => 200, 'duration' => 40])
        ->create();

    $response = $this->getJson("/telescope-sarto/batches/{$this->batchId}/explain");

    $issues = $response->json('issues');
    expect($issues)->not->toBeEmpty();
    // Either "ok" or no high-severity issues
    $types = array_column($issues, 'type');
    expect($types)->toContain('ok');
});

it('reports slow_queries issue when batch has slow queries', function () {
    TelescopeEntryFactory::new()->type('request')->batchId($this->batchId)->create();
    TelescopeEntryFactory::new()
        ->type('query')
        ->batchId($this->batchId)
        ->content(['sql' => 'SELECT * FROM orders', 'time' => 800, 'slow' => true])
        ->create();

    $response = $this->getJson("/telescope-sarto/batches/{$this->batchId}/explain");

    $types = array_column($response->json('issues'), 'type');
    expect($types)->toContain('slow_queries');

    $perf = $response->json('performance');
    expect($perf['slow_queries'])->toBe(1);
});

it('reports n_plus_one issue when three or more identical queries exist', function () {
    TelescopeEntryFactory::new()->type('request')->batchId($this->batchId)->create();

    // Same hash → N+1 detection
    $hash = md5('SELECT * FROM users WHERE id = ?');
    for ($i = 0; $i < 3; $i++) {
        TelescopeEntryFactory::new()
            ->type('query')
            ->batchId($this->batchId)
            ->content(['sql' => 'SELECT * FROM users WHERE id = ?', 'time' => 2, 'hash' => $hash])
            ->create();
    }

    $response = $this->getJson("/telescope-sarto/batches/{$this->batchId}/explain");

    $types = array_column($response->json('issues'), 'type');
    expect($types)->toContain('n_plus_one');
    expect($response->json('performance.n_plus_one_groups'))->toBeGreaterThanOrEqual(1);
});
