<?php

use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;

beforeEach(function () {
    $batchId = 'batch-tree-test-' . uniqid();
    $this->batchId = $batchId;

    // Primary request entry
    $this->primary = TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($batchId)
        ->content(['method' => 'GET', 'uri' => '/api/orders', 'response_status' => 200])
        ->create();

    // Siblings
    $this->query1 = TelescopeEntryFactory::new()
        ->type('query')
        ->batchId($batchId)
        ->content(['sql' => 'SELECT * FROM orders', 'time' => 12])
        ->create();

    $this->query2 = TelescopeEntryFactory::new()
        ->type('query')
        ->batchId($batchId)
        ->content(['sql' => 'SELECT * FROM users WHERE id = 1', 'time' => 5])
        ->create();

    $this->model = TelescopeEntryFactory::new()
        ->type('model')
        ->batchId($batchId)
        ->content(['model' => 'App\Models\Order', 'action' => 'retrieved'])
        ->create();
});

it('returns primary and grouped entries for a valid batch_id', function () {
    // Act
    $response = $this->getJson('/telescope-lens/batch-tree?batch_id=' . $this->batchId);

    // Assert
    $response->assertStatus(200);
    $response->assertJsonStructure([
        'batch_id',
        'total',
        'primary' => ['uuid', 'type', 'content', 'sequence'],
        'grouped',
    ]);

    expect($response->json('total'))->toBe(4);
    expect($response->json('batch_id'))->toBe($this->batchId);
});

it('identifies the request type entry as primary', function () {
    // Act
    $response = $this->getJson('/telescope-lens/batch-tree?batch_id=' . $this->batchId);

    // Assert
    expect($response->json('primary.type'))->toBe('request');
    expect($response->json('primary.uuid'))->toBe($this->primary->uuid);
});

it('groups siblings by type', function () {
    // Act
    $response = $this->getJson('/telescope-lens/batch-tree?batch_id=' . $this->batchId);

    // Assert
    $grouped = $response->json('grouped');
    expect($grouped)->toHaveKey('query');
    expect($grouped)->toHaveKey('model');
    expect(count($grouped['query']))->toBe(2);
    expect(count($grouped['model']))->toBe(1);
});

it('includes sequence in each grouped entry', function () {
    // Act
    $response = $this->getJson('/telescope-lens/batch-tree?batch_id=' . $this->batchId);

    // Assert
    $firstQuery = $response->json('grouped.query.0');
    expect($firstQuery)->toHaveKey('sequence');
});

it('returns 400 when batch_id is missing', function () {
    // Act
    $response = $this->getJson('/telescope-lens/batch-tree');

    // Assert
    $response->assertStatus(400);
    $response->assertJson(['error' => 'Missing batch_id']);
});

it('returns 404 when batch_id does not match any entries', function () {
    // Act
    $response = $this->getJson('/telescope-lens/batch-tree?batch_id=nonexistent-batch-id');

    // Assert
    $response->assertStatus(404);
});

it('selects request as primary even when job has a lower sequence number', function () {
    // Simulate Telescope's real recording order: job is stored before the request
    // because RequestWatcher fires at terminate() (after the response), while
    // job watchers fire mid-request. So job gets a lower sequence than the request.
    $batchId = 'batch-seqtest-' . uniqid();

    // Insert job first → gets a lower sequence (auto-increment)
    $job = TelescopeEntryFactory::new()
        ->type('job')
        ->batchId($batchId)
        ->content(['name' => 'App\\Jobs\\SendInvoiceJob', 'status' => 'processed'])
        ->create();

    // Insert request second → gets a higher sequence
    $request = TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($batchId)
        ->content(['method' => 'POST', 'uri' => '/api/invoices', 'response_status' => 201])
        ->create();

    $response = $this->getJson('/telescope-lens/batch-tree?batch_id=' . $batchId);

    $response->assertStatus(200);

    // The request was stored last (highest sequence) → it is the outermost context
    // → it must be selected as primary, not the job.
    expect($response->json('primary.type'))->toBe('request');
    expect($response->json('primary.uuid'))->toBe($request->uuid);
});

it('selects the job as primary even when it falls outside the display limit window', function () {
    // Simulate a large batch where many secondary entries (logs, queries) are stored
    // before the job entry. With a small display limit the job could be outside the
    // fetched window if we relied on the $entries collection for primary selection.
    $batchId = 'batch-limittest-' . uniqid();

    // Insert 5 log entries first (lower sequences) — mimics child entries recorded early
    for ($i = 0; $i < 5; $i++) {
        TelescopeEntryFactory::new()
            ->type('log')
            ->batchId($batchId)
            ->content(['level' => 'info', 'message' => "Step $i"])
            ->create();
    }

    // Insert the job entry last (highest sequence) — the real primary
    $job = TelescopeEntryFactory::new()
        ->type('job')
        ->batchId($batchId)
        ->content(['name' => 'App\\Jobs\\ProcessInvoices', 'status' => 'processed'])
        ->create();

    // Use limit=3 so the job entry (7th inserted) is outside the display window
    $response = $this->getJson('/telescope-lens/batch-tree?batch_id=' . $batchId . '&limit=3');

    $response->assertStatus(200);
    expect($response->json('primary.type'))->toBe('job');
    expect($response->json('primary.uuid'))->toBe($job->uuid);
});

it('uses dispatch root trigger as primary when dispatch_batch_id is provided (async job)', function () {
    // Simulates an async queued job:
    //   - dispatchBatchId: the schedule/request batch that dispatched the job
    //   - executionBatchId: the worker batch (only queries/logs/models)
    $dispatchBatchId  = 'dispatch-batch-' . uniqid();
    $executionBatchId = 'exec-batch-' . uniqid();

    // Dispatch batch: contains the schedule entry (root trigger) + job entry
    $schedule = TelescopeEntryFactory::new()
        ->type('schedule')
        ->batchId($dispatchBatchId)
        ->content(['command' => 'app:group-invoices'])
        ->create();

    // Execution batch: only worker entries (no schedule entry here)
    $execQuery = TelescopeEntryFactory::new()
        ->type('query')
        ->batchId($executionBatchId)
        ->content(['sql' => 'SELECT * FROM invoices', 'time' => 12])
        ->create();

    $execLog = TelescopeEntryFactory::new()
        ->type('log')
        ->batchId($executionBatchId)
        ->content(['level' => 'info', 'message' => 'Job started'])
        ->create();

    // Request: batch_id=executionBatchId, dispatch_batch_id=dispatchBatchId
    $response = $this->getJson(
        '/telescope-lens/batch-tree'
        . '?batch_id=' . $executionBatchId
        . '&dispatch_batch_id=' . $dispatchBatchId
    );

    $response->assertStatus(200);

    // Primary must be the schedule from the dispatch batch (the root trigger)
    expect($response->json('primary.type'))->toBe('schedule');
    expect($response->json('primary.uuid'))->toBe($schedule->uuid);

    // Execution entries appear in grouped
    expect($response->json('grouped'))->toHaveKey('query');
    expect($response->json('grouped'))->toHaveKey('log');

    // dispatch_batch_id exposed so SPA can offer "View dispatch context" link
    expect($response->json('dispatch_batch_id'))->toBe($dispatchBatchId);
});
