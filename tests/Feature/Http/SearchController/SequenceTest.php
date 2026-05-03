<?php

use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;

beforeEach(function () {
    $batchId = 'sequence-test-' . uniqid();
    $this->batchId = $batchId;

    // Create entries in sequence: request, gate, query, model, log
    $this->entry1 = TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($batchId)
        ->content(['method' => 'GET', 'uri' => '/api/products'])
        ->create();

    $this->entry2 = TelescopeEntryFactory::new()
        ->type('gate')
        ->batchId($batchId)
        ->content(['ability' => 'view-products', 'result' => 'allowed'])
        ->create();

    $this->entry3 = TelescopeEntryFactory::new()
        ->type('query')
        ->batchId($batchId)
        ->content(['sql' => 'SELECT * FROM products', 'time' => 8])
        ->create();

    $this->entry4 = TelescopeEntryFactory::new()
        ->type('model')
        ->batchId($batchId)
        ->content(['model' => 'App\Models\Product', 'action' => 'retrieved'])
        ->create();

    $this->entry5 = TelescopeEntryFactory::new()
        ->type('log')
        ->batchId($batchId)
        ->content(['level' => 'info', 'message' => 'Products fetched'])
        ->create();
});

it('returns entries ordered by sequence ascending', function () {
    // Act
    $response = $this->getJson('/telescope-lens/sequence?batch_id=' . $this->batchId);

    // Assert
    $response->assertStatus(200);
    $entries = $response->json('entries');
    expect(count($entries))->toBe(5);

    // Verify sequence is ascending
    $sequences = array_column($entries, 'sequence');
    expect($sequences)->toBe(array_values(array_filter($sequences, fn ($s) => $s !== null))
        ? collect($sequences)->filter()->sort()->values()->toArray()
        : $sequences);
});

it('includes delta_ms for each entry', function () {
    // Act
    $response = $this->getJson('/telescope-lens/sequence?batch_id=' . $this->batchId);

    // Assert
    $entries = $response->json('entries');
    foreach ($entries as $entry) {
        expect($entry)->toHaveKey('delta_ms');
        expect($entry['delta_ms'])->toBeGreaterThanOrEqual(0);
    }
});

it('first entry has delta_ms of zero', function () {
    // Act
    $response = $this->getJson('/telescope-lens/sequence?batch_id=' . $this->batchId);

    // Assert
    $firstEntry = $response->json('entries.0');
    expect($firstEntry['delta_ms'])->toBe(0);
});

it('returns total count and duration_ms', function () {
    // Act
    $response = $this->getJson('/telescope-lens/sequence?batch_id=' . $this->batchId);

    // Assert
    $response->assertJsonStructure(['entries', 'total', 'duration_ms', 'batch_id']);
    expect($response->json('total'))->toBe(5);
    expect($response->json('duration_ms'))->toBeGreaterThanOrEqual(0);
});

it('returns 400 when batch_id is missing', function () {
    // Act
    $response = $this->getJson('/telescope-lens/sequence');

    // Assert
    $response->assertStatus(400);
    $response->assertJson(['error' => 'Missing batch_id']);
});

it('returns empty entries array for unknown batch_id', function () {
    // Act
    $response = $this->getJson('/telescope-lens/sequence?batch_id=nonexistent-batch-999');

    // Assert
    $response->assertStatus(200);
    expect($response->json('entries'))->toBe([]);
    expect($response->json('total'))->toBe(0);
});

it('prepends dispatch root trigger with is_root_trigger=true when dispatch_batch_id provided (async job)', function () {
    $dispatchBatchId  = 'dispatch-seq-' . uniqid();
    $executionBatchId = 'exec-seq-' . uniqid();

    // Dispatch batch contains the triggering request
    $triggerRequest = TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($dispatchBatchId)
        ->content(['method' => 'POST', 'uri' => '/api/invoices', 'response_status' => 200])
        ->create();

    // Execution batch contains worker entries
    $execQuery = TelescopeEntryFactory::new()
        ->type('query')
        ->batchId($executionBatchId)
        ->content(['sql' => 'SELECT * FROM invoices', 'time' => 8])
        ->create();

    $execLog = TelescopeEntryFactory::new()
        ->type('log')
        ->batchId($executionBatchId)
        ->content(['level' => 'info', 'message' => 'Processing invoice'])
        ->create();

    $response = $this->getJson(
        '/telescope-lens/sequence'
        . '?batch_id=' . $executionBatchId
        . '&dispatch_batch_id=' . $dispatchBatchId
    );

    $response->assertStatus(200);
    $entries = $response->json('entries');

    // Should have execution entries + 1 prepended root trigger
    expect(count($entries))->toBe(3);

    // First entry must be the root trigger
    expect($entries[0]['uuid'])->toBe($triggerRequest->uuid);
    expect($entries[0]['is_root_trigger'])->toBeTrue();

    // primary_uuid must point to the root trigger
    expect($response->json('primary_uuid'))->toBe($triggerRequest->uuid);
});
