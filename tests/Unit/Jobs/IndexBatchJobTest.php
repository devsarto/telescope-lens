<?php

use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Jobs\IndexBatchJob;
use DevSarto\TelescopeLens\Services\Embedder;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\DB;

// Minimal stub vector returned from the embedder.
$stubVector = array_fill(0, 384, 0.1);

it('embeds and upserts a normal batch to the vector store', function () use ($stubVector) {
    TelescopeEntryFactory::new()->type('request')->batchId('batch-001')
        ->content(['uri' => '/api/orders', 'method' => 'GET', 'response_status' => 200, 'duration' => 50])->create();
    TelescopeEntryFactory::new()->type('query')->batchId('batch-001')->create();

    $embedder    = Mockery::mock(Embedder::class);
    $vectorStore = Mockery::mock(VectorStore::class);

    $embedder->shouldReceive('embed')->once()->andReturn($stubVector);
    $vectorStore->shouldReceive('upsertBatch')->once()->andReturn(true);

    $job = new IndexBatchJob('batch-001', false);
    $job->handle($embedder, $vectorStore);
});

it('updates search_text on all entries in the batch', function () use ($stubVector) {
    TelescopeEntryFactory::new()->type('request')->batchId('batch-upd')
        ->content(['uri' => '/api/ping', 'method' => 'GET', 'response_status' => 200, 'duration' => 10])->create();

    $embedder    = Mockery::mock(Embedder::class)->shouldIgnoreMissing();
    $vectorStore = Mockery::mock(VectorStore::class)->shouldIgnoreMissing();

    $embedder->shouldReceive('embed')->andReturn($stubVector);
    $vectorStore->shouldReceive('upsertBatch')->andReturn(true);

    $job = new IndexBatchJob('batch-upd', false);
    $job->handle($embedder, $vectorStore);

    $searchText = DB::connection('testing')->table('telescope_entries')
        ->where('batch_id', 'batch-upd')
        ->value('search_text');

    expect($searchText)->not->toBeNull();
});

it('skips embed and upsert when search_text hash is unchanged (idempotency)', function () use ($stubVector) {
    // Pre-seed with a known search_text so the hash check triggers.
    $entry = TelescopeEntryFactory::new()->type('request')->batchId('batch-idem')
        ->content(['uri' => '/api/users', 'method' => 'GET', 'response_status' => 200, 'duration' => 20])->create();

    // Run once to populate search_text.
    $embedder    = Mockery::mock(Embedder::class)->shouldIgnoreMissing();
    $vectorStore = Mockery::mock(VectorStore::class)->shouldIgnoreMissing();
    $embedder->shouldReceive('embed')->once()->andReturn($stubVector);
    $vectorStore->shouldReceive('upsertBatch')->once()->andReturn(true);

    $job = new IndexBatchJob('batch-idem', false);
    $job->handle($embedder, $vectorStore);

    // Run a second time — embed and upsert must NOT be called again.
    $embedder2    = Mockery::mock(Embedder::class);
    $vectorStore2 = Mockery::mock(VectorStore::class);
    $embedder2->shouldNotReceive('embed');
    $vectorStore2->shouldNotReceive('upsertBatch');

    $job2 = new IndexBatchJob('batch-idem', false);
    $job2->handle($embedder2, $vectorStore2);
});

it('handles synthetic (standalone) entries using uuid as batch_id', function () use ($stubVector) {
    $entry = TelescopeEntryFactory::new()->type('event')
        ->content(['name' => 'App\\Events\\OrderCreated', 'payload' => []])->create();

    $embedder    = Mockery::mock(Embedder::class);
    $vectorStore = Mockery::mock(VectorStore::class);

    $embedder->shouldReceive('embed')->once()->andReturn($stubVector);
    $vectorStore->shouldReceive('upsertBatch')->once()->andReturn(true);

    $job = new IndexBatchJob($entry->uuid, true);
    $job->handle($embedder, $vectorStore);
});

it('does nothing when the batch has no entries in the DB', function () {
    $embedder    = Mockery::mock(Embedder::class);
    $vectorStore = Mockery::mock(VectorStore::class);

    $embedder->shouldNotReceive('embed');
    $vectorStore->shouldNotReceive('upsertBatch');

    $job = new IndexBatchJob('non-existent-batch', false);
    $job->handle($embedder, $vectorStore);
});

it('re-throws exceptions so the queue retries the job', function () use ($stubVector) {
    TelescopeEntryFactory::new()->type('request')->batchId('batch-err')
        ->content(['uri' => '/api/fail', 'method' => 'POST', 'response_status' => 500, 'duration' => 5])->create();

    $embedder    = Mockery::mock(Embedder::class);
    $vectorStore = Mockery::mock(VectorStore::class);

    $embedder->shouldReceive('embed')->andReturn($stubVector);
    $vectorStore->shouldReceive('upsertBatch')->andThrow(new RuntimeException('Qdrant unreachable'));

    $job = new IndexBatchJob('batch-err', false);

    expect(fn () => $job->handle($embedder, $vectorStore))
        ->toThrow(RuntimeException::class, 'Qdrant unreachable');
});
