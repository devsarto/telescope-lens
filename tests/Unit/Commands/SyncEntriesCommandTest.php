<?php

use DevSarto\TelescopeLens\Jobs\IndexBatchJob;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

it('sync-entries --dry-run completes without dispatching jobs', function () {
    // Arrange
    Bus::fake();
    TelescopeEntryFactory::new()->type('request')->batchId('batch-001')->create();
    TelescopeEntryFactory::new()->type('query')->batchId('batch-001')->create();

    // Act — dry-run must not throw and must not dispatch any jobs
    expect(fn () => Artisan::call('telescope-lens:sync-entries', ['--dry-run' => true]))
        ->not->toThrow(Throwable::class);

    Bus::assertNothingDispatched();
});

it('sync-entries dispatches IndexBatchJob for each distinct batch_id', function () {
    // Arrange
    Bus::fake();

    // Create the telescope_vectors table so the resume checkpoint query succeeds.
    DB::statement('CREATE TABLE IF NOT EXISTS telescope_vectors (uuid VARCHAR(36) PRIMARY KEY, embedded_at TEXT NULL)');

    TelescopeEntryFactory::new()->type('request')->batchId('batch-aaa')->create();
    TelescopeEntryFactory::new()->type('query')->batchId('batch-aaa')->create();
    TelescopeEntryFactory::new()->type('exception')->batchId('batch-bbb')->create();

    // Act
    Artisan::call('telescope-lens:sync-entries');

    // Assert — one job per unique batch_id
    Bus::assertDispatched(IndexBatchJob::class, fn ($job) => $job->telescopeBatchId === 'batch-aaa' && ! $job->isSynthetic);
    Bus::assertDispatched(IndexBatchJob::class, fn ($job) => $job->telescopeBatchId === 'batch-bbb' && ! $job->isSynthetic);

    DB::statement('DROP TABLE IF EXISTS telescope_vectors');
});

it('sync-entries --reindex calls VectorStore::reset then re-indexes all entries', function () {
    Bus::fake();

    DB::statement('CREATE TABLE IF NOT EXISTS telescope_vectors (uuid VARCHAR(36) PRIMARY KEY, embedded_at TEXT NULL)');
    // Seed an already-indexed vector so we can confirm --reindex re-queues it anyway
    DB::table('telescope_vectors')->insert(['uuid' => 'batch-zzz', 'embedded_at' => now()->toDateTimeString()]);

    TelescopeEntryFactory::new()->type('request')->batchId('batch-zzz')->create();

    $mockStore = Mockery::mock(\DevSarto\TelescopeLens\Contracts\VectorStore::class);
    $mockStore->shouldReceive('reset')->once()->andReturn(true);
    app()->instance(\DevSarto\TelescopeLens\Contracts\VectorStore::class, $mockStore);

    $exitCode = Artisan::call('telescope-lens:sync-entries', ['--reindex' => true, '--force' => true]);

    expect($exitCode)->toBe(0);
    Bus::assertDispatched(IndexBatchJob::class, fn ($job) => $job->telescopeBatchId === 'batch-zzz');

    DB::statement('DROP TABLE IF EXISTS telescope_vectors');
});
