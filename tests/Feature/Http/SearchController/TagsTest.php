<?php

use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;

it('returns tags with counts', function () {
    // Arrange
    TelescopeEntryFactory::new()->type('request')->withUser(1, 'Alice', 'alice@example.com')->create();
    TelescopeEntryFactory::new()->type('request')->withUser(1, 'Alice', 'alice@example.com')->create();
    TelescopeEntryFactory::new()->type('request')->withUser(2, 'Bob', 'bob@example.com')->create();
    TelescopeEntryFactory::new()->type('model')->withTag('App\\Models\\Order:42')->create();

    // Act
    $response = $this->getJson('/telescope-sarto/tags');

    // Assert
    $response->assertStatus(200);
    $response->assertJsonStructure(['tags' => [['tag', 'count']]]);

    $tags = collect($response->json('tags'))->keyBy('tag');
    expect((int) $tags->get('Auth:1')['count'])->toBe(2)
        ->and((int) $tags->get('Auth:2')['count'])->toBe(1)
        ->and((int) $tags->get('App\\Models\\Order:42')['count'])->toBe(1);
});

it('filters tags by q parameter', function () {
    // Arrange
    TelescopeEntryFactory::new()->type('request')->withUser(1, 'Alice', 'alice@example.com')->create();
    TelescopeEntryFactory::new()->type('model')->withTag('App\\Models\\User:1')->create();
    TelescopeEntryFactory::new()->type('model')->withTag('App\\Models\\Order:99')->create();

    // Act
    $response = $this->getJson('/telescope-sarto/tags?q=' . urlencode('App\\Models\\User'));

    // Assert
    $response->assertStatus(200);
    $tags = collect($response->json('tags'))->pluck('tag')->toArray();
    expect($tags)->toContain('App\\Models\\User:1')
        ->not->toContain('Auth:1')
        ->not->toContain('App\\Models\\Order:99');
});
