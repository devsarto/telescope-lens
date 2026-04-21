<?php

use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;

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
    $response = $this->getJson('/telescope-sarto/batch-tree?batch_id=' . $this->batchId);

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
    $response = $this->getJson('/telescope-sarto/batch-tree?batch_id=' . $this->batchId);

    // Assert
    expect($response->json('primary.type'))->toBe('request');
    expect($response->json('primary.uuid'))->toBe($this->primary->uuid);
});

it('groups siblings by type', function () {
    // Act
    $response = $this->getJson('/telescope-sarto/batch-tree?batch_id=' . $this->batchId);

    // Assert
    $grouped = $response->json('grouped');
    expect($grouped)->toHaveKey('query');
    expect($grouped)->toHaveKey('model');
    expect(count($grouped['query']))->toBe(2);
    expect(count($grouped['model']))->toBe(1);
});

it('includes sequence in each grouped entry', function () {
    // Act
    $response = $this->getJson('/telescope-sarto/batch-tree?batch_id=' . $this->batchId);

    // Assert
    $firstQuery = $response->json('grouped.query.0');
    expect($firstQuery)->toHaveKey('sequence');
});

it('returns 400 when batch_id is missing', function () {
    // Act
    $response = $this->getJson('/telescope-sarto/batch-tree');

    // Assert
    $response->assertStatus(400);
    $response->assertJson(['error' => 'Missing batch_id']);
});

it('returns 404 when batch_id does not match any entries', function () {
    // Act
    $response = $this->getJson('/telescope-sarto/batch-tree?batch_id=nonexistent-batch-id');

    // Assert
    $response->assertStatus(404);
});
