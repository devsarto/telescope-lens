<?php

use DevSarto\TelescopeSarto\Services\BatchExpander;
use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;

it('returns original UUIDs when entries have no batch_id', function () {
    // Arrange — log entries typically have no meaningful shared batch
    $entry = TelescopeEntryFactory::new()->type('log')->create();

    $expander = new BatchExpander();

    // Act
    $result = $expander->expand([$entry->uuid]);

    // Assert — no siblings found, original uuid still included
    expect($result)->toContain($entry->uuid);
});

it('expands to all siblings in the same batch', function () {
    // Arrange — 3 entries share same batch
    $batchId = 'batch-expand-test-001';
    $req   = TelescopeEntryFactory::new()->type('request')->batchId($batchId)->create();
    $query = TelescopeEntryFactory::new()->type('query')->batchId($batchId)->create();
    $gate  = TelescopeEntryFactory::new()->type('gate')->batchId($batchId)->create();

    // This entry is in a different batch — should NOT be included
    $other = TelescopeEntryFactory::new()->type('log')->batchId('other-batch')->create();

    $expander = new BatchExpander();

    // Act — start from just the gate uuid
    $result = $expander->expand([$gate->uuid]);

    // Assert
    expect($result)->toContain($req->uuid)
        ->toContain($query->uuid)
        ->toContain($gate->uuid)
        ->not->toContain($other->uuid);
});

it('respects max_siblings limit', function () {
    // Arrange — create 10 siblings
    $batchId = 'batch-max-sibling-test';
    $uuids = [];
    foreach (range(1, 10) as $i) {
        $uuids[] = TelescopeEntryFactory::new()->type('query')->batchId($batchId)->create()->uuid;
    }

    $expander = new BatchExpander();

    // Act — expand with max 3 siblings
    $result = $expander->expand([$uuids[0]], maxSiblings: 3);

    // Assert
    expect(count($result))->toBeLessThanOrEqual(3);
});

it('prioritises exception entries first in expanded results', function () {
    // Arrange
    $batchId = 'batch-priority-test';
    $query  = TelescopeEntryFactory::new()->type('query')->batchId($batchId)->create();
    $req    = TelescopeEntryFactory::new()->type('request')->batchId($batchId)->create();
    $except = TelescopeEntryFactory::new()->type('exception')->batchId($batchId)->create();

    $expander = new BatchExpander();

    // Act
    $result = $expander->expand([$query->uuid]);

    // Assert — exception uuid should appear before request and query in result
    $exIdx  = array_search($except->uuid, $result);
    $reqIdx = array_search($req->uuid, $result);
    expect($exIdx)->toBeLessThan($reqIdx);
});
