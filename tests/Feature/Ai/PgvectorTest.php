<?php

use DevSarto\TelescopeLens\Dtos\VectorPoint;
use DevSarto\TelescopeLens\Services\PgvectorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The pgvector store on a real PostgreSQL that has the extension (LENS_TEST_DB=pgsql).
 */

beforeEach(function () {
    config(['telescope-lens.embedding.provider' => 'openai', 'telescope-lens.embedding.model' => null, 'telescope-lens.vector_store.driver' => 'pgvector']);
});

$noPgvector = function () {
    if (strtolower((string) getenv('LENS_TEST_DB')) !== 'pgsql') {
        return true;
    }

    return DB::connection('testing')->selectOne("SELECT 1 FROM pg_available_extensions WHERE name = 'vector'") === null;
};

function pointOf(string $uuid, int $dimensions, float $first): VectorPoint
{
    return new VectorPoint($uuid, [$first, ...array_fill(0, $dimensions - 1, 0.1)], ['type' => 'request', 'created_at' => now()->toDateTimeString()]);
}

function hasHnswIndex(): bool
{
    return DB::connection('testing')->selectOne("SELECT 1 FROM pg_indexes WHERE indexname = 'telescope_vectors_vector_hnsw_idx'") !== null;
}

it('gets its column when chosen after the migration ran, sized for the model', function () {
    // The migration ran while the store was still the default, Qdrant.
    config(['telescope-lens.vector_store.driver' => 'qdrant']);
    Schema::connection('testing')->dropIfExists('telescope_vectors');
    (require __DIR__ . '/../../../database/migrations/2024_01_01_000002_create_telescope_vectors_table.php')->up();
    expect(Schema::connection('testing')->hasColumn('telescope_vectors', 'vector'))->toBeFalse();

    $store = new PgvectorService();
    $store->prepare();
    $store->prepare(); // again: nothing to do

    $store->upsertBatch([pointOf('near', 1536, 1.0), pointOf('far', 1536, -9.0)]);
    expect($store->search([1.0, ...array_fill(0, 1535, 0.1)]))->toBe(['near', 'far'])
        ->and(hasHnswIndex())->toBeTrue();
})->skip($noPgvector, 'needs PostgreSQL with pgvector');

it('refuses another dimension without deleting, and --reindex changes it', function () {
    $store = new PgvectorService();
    $store->prepare();
    $store->upsertBatch([pointOf('kept', 1536, 1.0)]);

    config(['telescope-lens.embedding.model' => 'text-embedding-3-large']);
    expect(fn () => $store->prepare())->toThrow(RuntimeException::class, '--reindex')
        ->and(DB::connection('testing')->table('telescope_vectors')->count())->toBe(1);

    $store->reset();
    $store->upsertBatch([pointOf('large', 3072, 1.0)]);
    expect($store->search([1.0, ...array_fill(0, 3071, 0.1)]))->toBe(['large'])
        ->and(hasHnswIndex())->toBeFalse(); // longer than pgvector can index
})->skip($noPgvector, 'needs PostgreSQL with pgvector');

it('says so when the telemetry database is not PostgreSQL', function () {
    expect(fn () => (new PgvectorService())->prepare())->toThrow(RuntimeException::class, 'TELESCOPE_PGVECTOR_CONNECTION');
})->skip(fn () => strtolower((string) getenv('LENS_TEST_DB')) === 'pgsql', 'is PostgreSQL');
