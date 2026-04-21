<?php

use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;

it('returns a list of types with counts', function () {
    // Arrange — query and log are secondary types, excluded from the types endpoint
    TelescopeEntryFactory::new()->type('request')->create();
    TelescopeEntryFactory::new()->type('request')->create();
    TelescopeEntryFactory::new()->type('exception')->create();
    TelescopeEntryFactory::new()->type('log')->create();    // hidden — secondary type
    TelescopeEntryFactory::new()->type('query')->create();  // hidden — secondary type

    // Act
    $response = $this->getJson('/telescope-sarto/types');

    // Assert
    $response->assertStatus(200);
    $response->assertJsonStructure(['types' => [['type', 'count']]]);

    $types = collect($response->json('types'))->keyBy('type');
    expect((int) $types->get('request')['count'])->toBe(2)
        ->and((int) $types->get('exception')['count'])->toBe(1)
        ->and($types->get('log'))->toBeNull()    // secondary — not returned
        ->and($types->get('query'))->toBeNull(); // secondary — not returned
});

it('returns zero types when no entries exist', function () {
    // Arrange — database is empty after setUp

    // Act
    $response = $this->getJson('/telescope-sarto/types');

    // Assert
    $response->assertStatus(200);
    $response->assertJson(['types' => []]);
});
