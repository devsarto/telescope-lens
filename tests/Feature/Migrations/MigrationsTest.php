<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * Regression tests for the migration registration / driver-guard fixes.
 *
 * Bug A: provider didn't loadMigrationsFrom() → `migrate` was a silent no-op.
 * Bug B: pgvector migration ran on every driver → blew up SQLite/MySQL/non-pgvector PG.
 */
beforeEach(function () {
    config()->set('database.connections.fresh', [
        'driver'   => 'sqlite',
        'database' => ':memory:',
        'prefix'   => '',
    ]);
    config()->set('telescope.storage.database.connection', 'fresh');

    Schema::connection('fresh')->dropIfExists('telescope_entries');
    Schema::connection('fresh')->create('telescope_entries', function ($table) {
        $table->bigIncrements('sequence');
        $table->uuid('uuid')->unique();
        $table->uuid('batch_id');
        $table->string('type', 20);
        $table->longText('content');
        $table->dateTime('created_at')->nullable();
    });
});

it('package migrations are auto-loaded by the service provider', function () {
    config()->set('telescope-sarto.vector_store.driver', 'qdrant');

    $exit = Artisan::call('migrate', ['--database' => 'fresh', '--force' => true]);
    expect($exit)->toBe(0);

    // search_text added to telescope_entries (always)
    expect(Schema::connection('fresh')->hasColumn('telescope_entries', 'search_text'))->toBeTrue();

    // telescope_vectors checkpoint table is created on every driver so
    // IndexBatchJob (content_hash) and SyncEntriesCommand (embedded_at) work.
    expect(Schema::connection('fresh')->hasTable('telescope_vectors'))->toBeTrue();
    expect(Schema::connection('fresh')->hasColumn('telescope_vectors', 'content_hash'))->toBeTrue();
    expect(Schema::connection('fresh')->hasColumn('telescope_vectors', 'embedded_at'))->toBeTrue();

    // The pgvector-specific `vector` column is NOT added on non-pgsql drivers.
    expect(Schema::connection('fresh')->hasColumn('telescope_vectors', 'vector'))->toBeFalse();
});

it('pgvector migration is a no-op on non-pgsql driver even when driver=pgvector', function () {
    config()->set('telescope-sarto.vector_store.driver', 'pgvector');

    $exit = Artisan::call('migrate', ['--database' => 'fresh', '--force' => true]);
    expect($exit)->toBe(0);

    // Checkpoint table exists (created by 000003), but the pgvector column does not.
    expect(Schema::connection('fresh')->hasTable('telescope_vectors'))->toBeTrue();
    expect(Schema::connection('fresh')->hasColumn('telescope_vectors', 'vector'))->toBeFalse();
});
