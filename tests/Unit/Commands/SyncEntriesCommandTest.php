<?php

use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\Artisan;

it('sync-entries command completes without calling dd()', function () {
    // Arrange — create a few telescope entries
    TelescopeEntryFactory::new()->type('request')->create();
    TelescopeEntryFactory::new()->type('query')->create();

    // Act & Assert — command runs without error or debug dumps
    expect(fn () => Artisan::call('telescope-sarto:sync-entries', ['--dry-run' => true]))
        ->not->toThrow(Throwable::class);
});

it('sync-entries command does not call embedEntry (only embed)', function () {
    // Arrange
    $embedder = Mockery::mock(\DevSarto\TelescopeSarto\Services\Embedder::class);
    $embedder->shouldNotReceive('embedEntry');
    $embedder->shouldReceive('embed')
        ->zeroOrMoreTimes()
        ->andReturn(array_fill(0, 384, 0.01));

    $qdrant = Mockery::mock(\DevSarto\TelescopeSarto\Services\QdrantService::class);
    $qdrant->shouldReceive('upsertBatch')->zeroOrMoreTimes()->andReturn(true);

    app()->instance(\DevSarto\TelescopeSarto\Services\Embedder::class, $embedder);
    app()->instance(\DevSarto\TelescopeSarto\Services\QdrantService::class, $qdrant);

    TelescopeEntryFactory::new()->type('log')->create();

    // Act
    Artisan::call('telescope-sarto:sync-entries');

    // Assert — Mockery will fail if embedEntry() is called
    Mockery::close();
    expect(true)->toBeTrue();
});
