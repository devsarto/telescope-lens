<?php

use DevSarto\TelescopeSarto\Contracts\VectorStore;
use DevSarto\TelescopeSarto\Services\Embedder;
use DevSarto\TelescopeSarto\Services\QueryProcessorService;
use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;

afterEach(function () {
    Mockery::close();
});

it('hydrates semantic vector hits stored as batch ids', function () {
    $batchId = 'batch-vector-hit-001';
    $request = TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($batchId)
        ->content(['uri' => '/api/orders', 'method' => 'GET', 'response_status' => 200])
        ->create();
    TelescopeEntryFactory::new()->type('query')->batchId($batchId)->shouldNotDisplayOnIndex()->create();

    $processor = Mockery::mock(QueryProcessorService::class);
    $processor->shouldReceive('process')->once()->andReturn([
        'cleaned_query' => 'orders request',
        'filters' => [],
        'exclude' => [],
        'time_hint' => null,
    ]);
    app()->instance(QueryProcessorService::class, $processor);

    $embedder = Mockery::mock(Embedder::class);
    $embedder->shouldReceive('embed')->once()->with('orders request')->andReturn([0.1, 0.2, 0.3]);
    app()->instance(Embedder::class, $embedder);

    $vectorStore = Mockery::mock(VectorStore::class);
    $vectorStore->shouldReceive('searchIndexableEntries')
        ->once()
        ->with([0.1, 0.2, 0.3], [], [], 50)
        ->andReturn([$batchId]);
    app()->instance(VectorStore::class, $vectorStore);

    $response = $this->getJson('/telescope-sarto/search?q=orders');

    $response->assertOk()
        ->assertJsonPath('type', 'ai_search')
        ->assertJsonPath('entries.0.uuid', $request->uuid)
        ->assertJsonPath('entries.0.batch_id', $batchId);
});

it('passes LLM exclude entry types to vector search as type exclusions', function () {
    $processor = Mockery::mock(QueryProcessorService::class);
    $processor->shouldReceive('process')->once()->andReturn([
        'cleaned_query' => 'failed jobs',
        'filters' => [],
        'exclude' => ['request'],
        'time_hint' => null,
    ]);
    app()->instance(QueryProcessorService::class, $processor);

    $embedder = Mockery::mock(Embedder::class);
    $embedder->shouldReceive('embed')->once()->andReturn([0.1]);
    app()->instance(Embedder::class, $embedder);

    $vectorStore = Mockery::mock(VectorStore::class);
    $vectorStore->shouldReceive('searchIndexableEntries')
        ->once()
        ->with([0.1], [], ['request'], 50)
        ->andReturn([]);
    app()->instance(VectorStore::class, $vectorStore);

    $this->getJson('/telescope-sarto/search?q=failed+jobs')->assertOk();
});

it('drops excluded types at SQL hydration so batch siblings cannot smuggle them in', function () {
    $batchId = 'batch-exclude-sibling';
    $job = TelescopeEntryFactory::new()
        ->type('job')
        ->batchId($batchId)
        ->content(['displayName' => 'SyncOrders', 'status' => 'failed'])
        ->create();
    // A sibling request exists in the same batch — vector store returns the
    // batch_id, but the user asked to exclude type=request.
    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($batchId)
        ->content(['uri' => '/internal', 'method' => 'POST', 'response_status' => 500])
        ->create();

    $processor = Mockery::mock(QueryProcessorService::class);
    $processor->shouldReceive('process')->once()->andReturn([
        'cleaned_query' => 'failed sync',
        'filters' => [],
        'exclude' => ['request'],
        'time_hint' => null,
    ]);
    app()->instance(QueryProcessorService::class, $processor);

    $embedder = Mockery::mock(Embedder::class);
    $embedder->shouldReceive('embed')->once()->andReturn([0.5]);
    app()->instance(Embedder::class, $embedder);

    // Pretend the vector store didn't filter (or filtered partially) and still
    // returned the batch — SQL hydration must apply the exclude itself.
    $vectorStore = Mockery::mock(VectorStore::class);
    $vectorStore->shouldReceive('searchIndexableEntries')
        ->once()
        ->andReturn([$batchId]);
    app()->instance(VectorStore::class, $vectorStore);

    $response = $this->getJson('/telescope-sarto/search?q=failed+sync');

    $response->assertOk();
    $uuids = collect($response->json('entries'))->pluck('uuid')->all();
    expect($uuids)->toContain($job->uuid)->toHaveCount(1);
});

it('returns hidden types from semantic search when explicitly filtered (eg type=query)', function () {
    $batchId = 'batch-explicit-query';
    $query = TelescopeEntryFactory::new()
        ->type('query')
        ->batchId($batchId)
        ->shouldNotDisplayOnIndex()
        ->content(['sql' => 'select * from orders', 'time' => 12.5, 'slow' => false])
        ->create();

    $processor = Mockery::mock(QueryProcessorService::class);
    $processor->shouldReceive('process')->once()->andReturn([
        'cleaned_query' => 'orders sql',
        'filters' => ['type' => 'query'],
        'exclude' => [],
        'time_hint' => null,
    ]);
    app()->instance(QueryProcessorService::class, $processor);

    $embedder = Mockery::mock(Embedder::class);
    $embedder->shouldReceive('embed')->once()->andReturn([0.7]);
    app()->instance(Embedder::class, $embedder);

    $vectorStore = Mockery::mock(VectorStore::class);
    $vectorStore->shouldReceive('searchIndexableEntries')
        ->once()
        ->andReturn([$batchId]);
    app()->instance(VectorStore::class, $vectorStore);

    $response = $this->getJson('/telescope-sarto/search?q=orders');

    $response->assertOk();
    $uuids = collect($response->json('entries'))->pluck('uuid')->all();
    expect($uuids)->toContain($query->uuid);
});

it('returns 429 when the search rate limit is exceeded', function () {
    config()->set('telescope-sarto.rate_limit.search', 1);

    $processor = Mockery::mock(QueryProcessorService::class);
    $processor->shouldReceive('process')->andReturn([
        'cleaned_query' => 'x',
        'filters' => [],
        'exclude' => [],
        'time_hint' => null,
    ]);
    app()->instance(QueryProcessorService::class, $processor);

    $embedder = Mockery::mock(Embedder::class);
    $embedder->shouldReceive('embed')->andReturn([0.1]);
    app()->instance(Embedder::class, $embedder);

    $vectorStore = Mockery::mock(VectorStore::class);
    $vectorStore->shouldReceive('searchIndexableEntries')->andReturn([]);
    app()->instance(VectorStore::class, $vectorStore);

    $this->getJson('/telescope-sarto/search?q=a')->assertOk();
    $this->getJson('/telescope-sarto/search?q=a')->assertStatus(429);
});
