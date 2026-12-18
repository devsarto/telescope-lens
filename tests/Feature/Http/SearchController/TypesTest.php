<?php

use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;

it('returns a list of types with counts', function () {
    // Arrange — query and log are secondary types, excluded from the types endpoint
    TelescopeEntryFactory::new()->type('request')->create();
    TelescopeEntryFactory::new()->type('request')->create();
    TelescopeEntryFactory::new()->type('exception')->create();
    TelescopeEntryFactory::new()->type('log')->create();    // hidden — secondary type
    TelescopeEntryFactory::new()->type('query')->create();  // hidden — secondary type

    // Act
    $response = $this->getJson('/telescope-lens/types');

    // Assert
    $response->assertStatus(200);
    $response->assertJsonStructure(['types' => [['type', 'count']]]);

    $types = collect($response->json('types'))->keyBy('type');
    expect((int) $types->get('request')['count'])->toBe(2)
        ->and((int) $types->get('exception')['count'])->toBe(1)
        ->and($types->get('log'))->toBeNull()    // secondary — not returned
        ->and($types->get('query'))->toBeNull(); // secondary — not returned
});

it('counts every entry row per type regardless of shared batch_id', function () {
    // Arrange — 5 job entries that all share the same batch_id (one request dispatched 5 jobs).
    // Each job is a distinct event and must appear individually in the type count.
    $sharedBatchId = (string) \Illuminate\Support\Str::uuid();
    for ($i = 0; $i < 5; $i++) {
        TelescopeEntryFactory::new()->type('job')->batchId($sharedBatchId)->create();
    }

    // 2 exception entries each in their own batch
    TelescopeEntryFactory::new()->type('exception')->create();
    TelescopeEntryFactory::new()->type('exception')->create();

    // Act
    $response = $this->getJson('/telescope-lens/types');

    // Assert — jobs: 5 rows → count = 5 (not 1); exceptions: 2 rows → count = 2
    $response->assertStatus(200);
    $types = collect($response->json('types'))->keyBy('type');

    expect((int) $types->get('job')['count'])->toBe(5)
        ->and((int) $types->get('exception')['count'])->toBe(2);
});

it('returns zero types when no entries exist', function () {
    // Arrange — database is empty after setUp

    // Act
    $response = $this->getJson('/telescope-lens/types');

    // Assert
    $response->assertStatus(200);
    $response->assertJson(['types' => []]);
});

it('counts only what the shared Explore filters leave, so a count matches its list', function () {
    TelescopeEntryFactory::new()->type('exception')->createdAt(now()->subMinutes(10)->toDateTimeString())->create();
    TelescopeEntryFactory::new()->type('exception')->createdAt(now()->subDays(3)->toDateTimeString())->create();
    TelescopeEntryFactory::new()->type('request')->createdAt(now()->subDays(3)->toDateTimeString())->create();

    $count = fn (string $query) => collect($this->getJson("/telescope-lens/types?{$query}")->json('types'))->keyBy('type')
        ->map(fn ($t) => (int) $t['count'])->all();

    expect($count(''))->toEqualCanonicalizing(['exception' => 2, 'request' => 1])
        ->and($count('time_range=1h'))->toBe(['exception' => 1])
        // Type-specific filters do not narrow the counts: the panel drops them for other types.
        ->and($count('time_range=1h&status=500'))->toBe(['exception' => 1]);

    $listed = $this->getJson('/telescope-lens/entries?index_only=1&type=exception&time_range=1h')->json('entries');
    expect($listed)->toHaveCount(1);
});
