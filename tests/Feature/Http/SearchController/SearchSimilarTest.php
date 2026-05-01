<?php

use DevSarto\TelescopeSarto\Contracts\VectorStore;
use DevSarto\TelescopeSarto\Services\Embedder;
use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->batchId = 'similar-source-' . uniqid();

    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/users', 'response_status' => 200])
        ->create();
});

it('returns 400 when batch_id is missing', function () {
    $response = $this->getJson('/telescope-sarto/search/similar');

    $response->assertStatus(400);
    $response->assertJson(['error' => 'batch_id is required']);
});

it('returns empty entries when vector store throws', function () {
    $embedder = Mockery::mock(Embedder::class);
    $embedder->shouldReceive('embed')->andThrow(new RuntimeException('no embedding service'));
    app()->instance(Embedder::class, $embedder);

    $response = $this->getJson('/telescope-sarto/search/similar?batch_id=' . $this->batchId);

    $response->assertStatus(200);
    $response->assertJson(['entries' => [], 'has_more' => false]);
});

it('returns empty entries when source batch is not found', function () {
    $response = $this->getJson('/telescope-sarto/search/similar?batch_id=nonexistent-batch-xyz');

    $response->assertStatus(200);
    $response->assertJson(['entries' => [], 'has_more' => false]);
});

it('returns similar batch entries when vector store returns matches', function () {
    // Source batch must have a non-empty search_text for the embedder to be invoked
    DB::connection('testing')
        ->table('telescope_entries')
        ->where('batch_id', $this->batchId)
        ->update(['search_text' => 'request GET /api/users 200']);

    // Create a "similar" batch to return
    $similarBatchId = 'similar-target-' . uniqid();
    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($similarBatchId)
        ->content(['method' => 'GET', 'uri' => '/api/users', 'response_status' => 200])
        ->create();

    $mockVector   = array_fill(0, 384, 0.01);
    $mockEmbedder = Mockery::mock(Embedder::class);
    $mockEmbedder->shouldReceive('embed')->once()->andReturn($mockVector);
    app()->instance(Embedder::class, $mockEmbedder);

    $mockVectorStore = Mockery::mock(VectorStore::class);
    $mockVectorStore->shouldReceive('search')
        ->once()
        ->with($mockVector, [], [], 6)
        ->andReturn([$this->batchId, $similarBatchId]);
    app()->instance(VectorStore::class, $mockVectorStore);

    $response = $this->getJson('/telescope-sarto/search/similar?batch_id=' . $this->batchId . '&limit=5');

    $response->assertStatus(200);
    $response->assertJsonStructure(['entries', 'has_more']);

    // Source batch should be excluded from results; similar batch should appear
    $uuids = array_column($response->json('entries'), 'batch_id');
    expect($uuids)->not->toContain($this->batchId);
});

it('uses stored search_text when embedding source batch for similar search', function () {
    DB::connection('testing')
        ->table('telescope_entries')
        ->where('batch_id', $this->batchId)
        ->update(['search_text' => 'canonical batch search text']);

    $mockVector = array_fill(0, 384, 0.02);
    $mockEmbedder = Mockery::mock(Embedder::class);
    $mockEmbedder->shouldReceive('embed')
        ->once()
        ->with('canonical batch search text')
        ->andReturn($mockVector);
    app()->instance(Embedder::class, $mockEmbedder);

    $mockVectorStore = Mockery::mock(VectorStore::class);
    $mockVectorStore->shouldReceive('search')
        ->once()
        ->with($mockVector, [], [], 6)
        ->andReturn([$this->batchId]);
    app()->instance(VectorStore::class, $mockVectorStore);

    $this->getJson('/telescope-sarto/search/similar?batch_id=' . $this->batchId . '&limit=5')
        ->assertStatus(200);
});
