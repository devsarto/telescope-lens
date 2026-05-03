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
    DB::statement('CREATE TABLE IF NOT EXISTS telescope_vectors (uuid TEXT PRIMARY KEY, embedded_at TEXT NULL)');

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
