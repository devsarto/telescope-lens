<?php

use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;

it('returns entry details for a valid uuid', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('request')->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries/' . $entry->uuid);

    // Assert
    $response->assertStatus(200);
    $response->assertJsonStructure([
        'entry'   => ['uuid', 'type', 'content', 'created_at', 'batch_id', 'family_hash', 'should_display_on_index'],
        'related' => ['same_batch'],
    ]);
    expect($response->json('entry.uuid'))->toBe($entry->uuid);
});

it('returns 404 for unknown uuid', function () {
    // Arrange
    $unknownUuid = '00000000-0000-0000-0000-000000000000';

    // Act
    $response = $this->getJson('/telescope-lens/entries/' . $unknownUuid);

    // Assert
    $response->assertStatus(404);
    $response->assertJson(['error' => 'Entry not found']);
});

it('includes same_batch related entries', function () {
    // Arrange
    $batchId      = 'batch-related-001';
    $mainEntry    = TelescopeEntryFactory::new()->type('request')->batchId($batchId)->create();
    $siblingOne   = TelescopeEntryFactory::new()->type('query')->batchId($batchId)->create();
    $siblingTwo   = TelescopeEntryFactory::new()->type('log')->batchId($batchId)->create();
    $unrelated    = TelescopeEntryFactory::new()->type('log')->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries/' . $mainEntry->uuid);

    // Assert
    $response->assertStatus(200);
    $batchUuids = collect($response->json('related.same_batch'))->pluck('uuid')->toArray();
    expect($batchUuids)->toContain($siblingOne->uuid)
        ->toContain($siblingTwo->uuid)
        ->not->toContain($mainEntry->uuid)
        ->not->toContain($unrelated->uuid);
});

it('uses execution batch for same_batch related entries when job has updated_batch_id', function () {
    // Arrange: async job dispatched by a schedule (dispatch batch)
    $dispatchBatchId   = 'dispatch-batch-001';
    $executionBatchId  = 'execution-batch-001';

    // The job entry lives in the dispatch batch; its content has updated_batch_id = execution batch
    $jobEntry = TelescopeEntryFactory::new()
        ->type('job')
        ->batchId($dispatchBatchId)
        ->content(['updated_batch_id' => $executionBatchId])
        ->create();

    // Dispatch siblings (other jobs from same schedule run) — should NOT appear in related
    $dispatchSibling = TelescopeEntryFactory::new()->type('job')->batchId($dispatchBatchId)->create();

    // Execution siblings (queries/logs from the worker run) — SHOULD appear in related
    $execQuery = TelescopeEntryFactory::new()->type('query')->batchId($executionBatchId)->create();
    $execLog   = TelescopeEntryFactory::new()->type('log')->batchId($executionBatchId)->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries/' . $jobEntry->uuid);

    // Assert: execution context siblings appear; dispatch siblings do not
    $response->assertStatus(200);
    $relatedUuids = collect($response->json('related.same_batch'))->pluck('uuid')->toArray();
    expect($relatedUuids)
        ->toContain($execQuery->uuid)
        ->toContain($execLog->uuid)
        ->not->toContain($dispatchSibling->uuid)
        ->not->toContain($jobEntry->uuid);
});
