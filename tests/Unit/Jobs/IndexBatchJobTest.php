<?php

use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Jobs\IndexBatchJob;
use DevSarto\TelescopeLens\Services\Embedder;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\DB;

// Minimal stub vector returned from the embedder.
$stubVector = array_fill(0, 384, 0.1);

beforeEach(function () {
    // A provider that needs no API key; the Embedder itself is mocked in every test.
    config()->set('telescope-lens.embedding.provider', 'ollama');
    config()->set('telescope-lens.vector_store.driver', 'qdrant');
});

/** The checkpoint table the real migration creates on every driver. */
function createCheckpointTable(): void
{
    Illuminate\Support\Facades\Schema::connection('testing')->create('telescope_vectors', function ($table) {
        $table->string('uuid', 36)->primary();
        $table->string('type', 50);
        $table->text('content')->nullable();
        $table->string('content_hash', 32)->nullable();
        $table->string('batch_id', 36)->nullable();
        $table->string('family_hash', 64)->nullable();
        $table->boolean('should_display_on_index')->default(true);
        $table->json('tags')->nullable();
        $table->timestamp('created_at')->nullable();
        $table->timestamp('embedded_at')->nullable();
    });
}

function seedIndexableBatch(string $batchId): void
{
    TelescopeEntryFactory::new()->type('request')->batchId($batchId)
        ->content(['uri' => '/api/orders', 'method' => 'GET', 'response_status' => 200, 'duration' => 50])->create();
}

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

it('stores the batch search text once, on the primary entry', function () use ($stubVector) {
    TelescopeEntryFactory::new()->type('query')->batchId('batch-upd')
        ->content(['sql' => 'select * from pings', 'time' => 1.2, 'connection' => 'mysql'])->create();
    TelescopeEntryFactory::new()->type('request')->batchId('batch-upd')
        ->content(['uri' => '/api/ping', 'method' => 'GET', 'response_status' => 200, 'duration' => 10])->create();
    TelescopeEntryFactory::new()->type('log')->batchId('batch-upd')
        ->content(['level' => 'info', 'message' => 'pong'])->create();

    $embedder    = Mockery::mock(Embedder::class)->shouldIgnoreMissing();
    $vectorStore = Mockery::mock(VectorStore::class)->shouldIgnoreMissing();

    $embedder->shouldReceive('embed')->andReturn($stubVector);
    $vectorStore->shouldReceive('upsertBatch')->andReturn(true);

    $job = new IndexBatchJob('batch-upd', false);
    $job->handle($embedder, $vectorStore);

    $rows = DB::connection('testing')->table('telescope_entries')->where('batch_id', 'batch-upd')->get();

    expect($rows->whereNotNull('search_text'))->toHaveCount(1);
    expect($rows->whereNotNull('search_text')->first()->type)->toBe('request');
    expect($rows->whereNotNull('search_text')->first()->search_text)->toContain('/api/ping')->toContain('pings');
});

it('clears the copies an earlier version left on sibling rows', function () {
    config()->set('telescope-lens.embedding.provider', 'none');
    TelescopeEntryFactory::new()->type('request')->batchId('batch-old')
        ->content(['uri' => '/api/old', 'method' => 'GET', 'response_status' => 200, 'duration' => 10])->create();
    TelescopeEntryFactory::new()->type('query')->batchId('batch-old')
        ->content(['sql' => 'select 1', 'time' => 1.0, 'connection' => 'mysql'])->create();
    DB::connection('testing')->table('telescope_entries')->where('batch_id', 'batch-old')->update(['search_text' => 'stale text']);

    (new IndexBatchJob('batch-old'))->handle(Mockery::mock(Embedder::class), Mockery::mock(VectorStore::class));

    $rows = DB::connection('testing')->table('telescope_entries')->where('batch_id', 'batch-old')->get();
    expect($rows->whereNotNull('search_text'))->toHaveCount(1);
    expect($rows->firstWhere('type', 'request')->search_text)->toContain('/api/old');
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

it('logs a failed embed instead of throwing, so the tracker never reports its own indexing', function () use ($stubVector) {
    TelescopeEntryFactory::new()->type('request')->batchId('batch-err')
        ->content(['uri' => '/api/fail', 'method' => 'POST', 'response_status' => 500, 'duration' => 5])->create();

    $embedder    = Mockery::mock(Embedder::class);
    $vectorStore = Mockery::mock(VectorStore::class);

    $embedder->shouldReceive('embed')->andReturn($stubVector);
    $vectorStore->shouldReceive('upsertBatch')->andThrow(new RuntimeException('Qdrant unreachable'));

    Illuminate\Support\Facades\Log::spy();

    // No exception leaves the job: a thrown one would be reported and become an issue.
    (new IndexBatchJob('batch-err', false))->handle($embedder, $vectorStore);

    Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->withArgs(fn ($message, $context = []) => str_contains($message, 'IndexBatchJob failed')
            && ($context['exception'] ?? '') === 'Qdrant unreachable')
        ->once();

});

it('writes the keyword search text but makes no embedding call when no provider is configured', function () {
    config()->set('telescope-lens.embedding.provider', 'none');
    seedIndexableBatch('batch-noai');

    $embedder    = Mockery::mock(Embedder::class);
    $vectorStore = Mockery::mock(VectorStore::class);
    $embedder->shouldNotReceive('embed');
    $vectorStore->shouldNotReceive('upsertBatch');

    (new IndexBatchJob('batch-noai'))->handle($embedder, $vectorStore);

    expect(DB::connection('testing')->table('telescope_entries')->where('batch_id', 'batch-noai')->value('search_text'))
        ->toContain('/api/orders');
});

it('treats a provider whose API key is missing as not configured', function () {
    config()->set('telescope-lens.embedding.provider', 'huggingface');
    config()->set('telescope-lens.embedding.hf_api_key', null);
    seedIndexableBatch('batch-nokey');

    $embedder = Mockery::mock(Embedder::class);
    $embedder->shouldNotReceive('embed');

    (new IndexBatchJob('batch-nokey'))->handle($embedder, Mockery::mock(VectorStore::class));

    expect(DB::connection('testing')->table('telescope_entries')->where('batch_id', 'batch-nokey')->value('search_text'))
        ->not->toBeNull();
});

it('embeds again after a failed attempt instead of treating the batch as done', function () use ($stubVector) {
    createCheckpointTable();
    seedIndexableBatch('batch-retry');

    $embedder = Mockery::mock(Embedder::class);
    $embedder->shouldReceive('embed')->twice()->andReturn($stubVector);

    $failing = Mockery::mock(VectorStore::class);
    $failing->shouldReceive('upsertBatch')->once()->andThrow(new RuntimeException('Qdrant unreachable'));

    (new IndexBatchJob('batch-retry'))->handle($embedder, $failing);

    // The keyword text was written by the failed run; the vector was not.
    expect(DB::connection('testing')->table('telescope_entries')->where('batch_id', 'batch-retry')->value('search_text'))->not->toBeNull();
    expect(DB::connection('testing')->table('telescope_vectors')->count())->toBe(0);

    $working = Mockery::mock(VectorStore::class);
    $working->shouldReceive('upsertBatch')->once()->andReturn(true);

    (new IndexBatchJob('batch-retry'))->handle($embedder, $working);

    $checkpoint = DB::connection('testing')->table('telescope_vectors')->where('uuid', 'batch-retry')->first();
    expect($checkpoint->content_hash)->toHaveLength(32);
    expect($checkpoint->embedded_at)->not->toBeNull();

    // A third run finds the checkpoint and does nothing (embed was expected exactly twice).
    (new IndexBatchJob('batch-retry'))->handle($embedder, Mockery::mock(VectorStore::class));
});

it('re-embeds an unchanged batch when forced, as sync-entries --reindex does', function () use ($stubVector) {
    createCheckpointTable();
    seedIndexableBatch('batch-force');

    $embedder    = Mockery::mock(Embedder::class);
    $vectorStore = Mockery::mock(VectorStore::class);
    $embedder->shouldReceive('embed')->twice()->andReturn($stubVector);
    $vectorStore->shouldReceive('upsertBatch')->twice()->andReturn(true);

    (new IndexBatchJob('batch-force'))->handle($embedder, $vectorStore);
    (new IndexBatchJob('batch-force'))->handle($embedder, $vectorStore);               // skipped
    (new IndexBatchJob('batch-force', false, true))->handle($embedder, $vectorStore);  // forced
});

it('pauses embedding after repeated failures so an outage does not slow every request', function () {
    config()->set('telescope-lens.embedding.failure_threshold', 2);
    createCheckpointTable();

    $embedder = Mockery::mock(Embedder::class);
    $embedder->shouldReceive('embed')->twice()->andThrow(new RuntimeException('connection timed out'));
    $vectorStore = Mockery::mock(VectorStore::class);

    foreach (['batch-down-1', 'batch-down-2'] as $batch) {
        seedIndexableBatch($batch);
        (new IndexBatchJob($batch))->handle($embedder, $vectorStore);
    }

    // Breaker is open: the third batch gets its keyword text and no embedding call.
    seedIndexableBatch('batch-down-3');
    (new IndexBatchJob('batch-down-3'))->handle($embedder, $vectorStore);

    expect(DevSarto\TelescopeLens\Support\EmbeddingAvailability::suspended())->toBeTrue();
    expect(DB::connection('testing')->table('telescope_entries')->where('batch_id', 'batch-down-3')->value('search_text'))->not->toBeNull();
});

it('stores the exception family hash, not the request\'s, on the vector', function () use ($stubVector) {
    TelescopeEntryFactory::new()->type('request')->batchId('batch-fam')
        ->content(['uri' => '/api/pay', 'method' => 'POST', 'response_status' => 500, 'duration' => 5])->create();
    $exception = TelescopeEntryFactory::new()->type('exception')->batchId('batch-fam')
        ->content(['class' => 'RuntimeException', 'message' => 'boom', 'file' => '/app/Pay.php', 'line' => 3])->create();
    DB::connection('testing')->table('telescope_entries')->where('uuid', $exception->uuid)->update(['family_hash' => 'fam-exception']);

    $embedder    = Mockery::mock(Embedder::class);
    $vectorStore = Mockery::mock(VectorStore::class);
    $embedder->shouldReceive('embed')->andReturn($stubVector);
    $vectorStore->shouldReceive('upsertBatch')->once()
        ->withArgs(fn (array $points) => $points[0]->payload['family_hash'] === 'fam-exception'
            && strlen($points[0]->payload['content_hash']) === 32)
        ->andReturn(true);

    (new IndexBatchJob('batch-fam'))->handle($embedder, $vectorStore);
});

it('stores valid UTF-8 wherever a long text is cut (Arabic, emoji)', function (int $offset) {
    config()->set('telescope-lens.embedding.provider', 'none');
    foreach (range(1, 12) as $i) {
        TelescopeEntryFactory::new()->type('log')->batchId('batch-utf8')
            ->content(['level' => 'error', 'message' => str_repeat('x', $offset) . str_repeat('خطأفيالدفع🚀', 30)])->create();
    }

    (new IndexBatchJob('batch-utf8'))->handle(Mockery::mock(Embedder::class), Mockery::mock(VectorStore::class));

    $text = DB::connection('testing')->table('telescope_entries')->where('batch_id', 'batch-utf8')->whereNotNull('search_text')->value('search_text');
    expect(mb_check_encoding($text, 'UTF-8'))->toBeTrue()->and(strlen($text))->toBeGreaterThan(1900)->toBeLessThanOrEqual(2000);
    $this->getJson('/telescope-lens/entries')->assertOk();
})->with([0, 1, 2, 3]);
