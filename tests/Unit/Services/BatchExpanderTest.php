<?php

use DevSarto\TelescopeLens\Services\BatchExpander;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;

it('returns ID unchanged when it matches no batch_id in the database', function () {
    $expander = new BatchExpander();

    // An ID that doesn't exist as a batch_id in the DB (e.g., a synthetic entry UUID)
    $result = $expander->expand(['non-existent-batch-id']);

    expect($result)->toBe(['non-existent-batch-id']);
});

it('returns the batch_id when entries with that batch_id exist', function () {
    $batchId = 'batch-expand-confirm-001';
    TelescopeEntryFactory::new()->type('request')->batchId($batchId)->create();
    TelescopeEntryFactory::new()->type('query')->batchId($batchId)->create();

    // An unrelated batch that should NOT bleed into results
    TelescopeEntryFactory::new()->type('log')->batchId('other-batch')->create();

    $result = (new BatchExpander())->expand([$batchId]);

    // The batch_id itself is returned (fetchVectorMatches drives the sibling fetch)
    expect($result)->toBe([$batchId]);
});

it('respects max_siblings limit by capping number of batch_ids returned', function () {
    // Create 5 distinct batches
    $batchIds = [];
    foreach (range(1, 5) as $i) {
        $batchIds[] = "batch-cap-test-{$i}";
        TelescopeEntryFactory::new()->type('request')->batchId("batch-cap-test-{$i}")->create();
    }

    $result = (new BatchExpander())->expand($batchIds, maxSiblings: 3);

    expect(count($result))->toBeLessThanOrEqual(3);
});

it('preserves synthetic entry UUIDs that do not match any batch_id', function () {
    // A real batch
    $batchId = 'batch-mixed-input';
    TelescopeEntryFactory::new()->type('request')->batchId($batchId)->create();

    // A synthetic ID (not a batch_id in the DB — e.g., a standalone entry's UUID)
    $syntheticId = 'synthetic-uuid-no-batch';

    $result = (new BatchExpander())->expand([$batchId, $syntheticId]);

    expect($result)->toContain($batchId)
        ->toContain($syntheticId);
});
