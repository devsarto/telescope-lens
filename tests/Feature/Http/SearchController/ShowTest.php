<?php

use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;

it('returns entry details for a valid uuid', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('request')->create();

    // Act
    $response = $this->getJson('/telescope-sarto/entries/' . $entry->uuid);

    // Assert
    $response->assertStatus(200);
    $response->assertJsonStructure([
        'entry'   => ['uuid', 'type', 'content', 'created_at', 'batch_id', 'family_hash', 'should_display_on_index'],
        'related' => ['same_batch', 'same_family'],
    ]);
    expect($response->json('entry.uuid'))->toBe($entry->uuid);
});

it('returns 404 for unknown uuid', function () {
    // Arrange
    $unknownUuid = '00000000-0000-0000-0000-000000000000';

    // Act
    $response = $this->getJson('/telescope-sarto/entries/' . $unknownUuid);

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
    $response = $this->getJson('/telescope-sarto/entries/' . $mainEntry->uuid);

    // Assert
    $response->assertStatus(200);
    $batchUuids = collect($response->json('related.same_batch'))->pluck('uuid')->toArray();
    expect($batchUuids)->toContain($siblingOne->uuid)
        ->toContain($siblingTwo->uuid)
        ->not->toContain($mainEntry->uuid)
        ->not->toContain($unrelated->uuid);
});

it('includes same_family related entries', function () {
    // Arrange
    $familyHash   = 'family-hash-xyz';
    $mainEntry    = TelescopeEntryFactory::new()->type('request')->familyHash($familyHash)->create();
    $familyMember = TelescopeEntryFactory::new()->type('request')->familyHash($familyHash)->create();
    $unrelated    = TelescopeEntryFactory::new()->type('request')->familyHash('other-hash')->create();

    // Act
    $response = $this->getJson('/telescope-sarto/entries/' . $mainEntry->uuid);

    // Assert
    $response->assertStatus(200);
    $familyUuids = collect($response->json('related.same_family'))->pluck('uuid')->toArray();
    expect($familyUuids)->toContain($familyMember->uuid)
        ->not->toContain($mainEntry->uuid)
        ->not->toContain($unrelated->uuid);
});
