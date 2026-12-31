<?php

require_once __DIR__ . '/WorkerHarness.php';

use DevSarto\TelescopeLens\Jobs\IndexBatchJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ChildJob;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Laravel\Telescope\Telescope;

/*
 * Indexing on a real worker must end. The worker deletes a job from the `jobs` table after
 * the job's own code ran: recorded, that one query is a new Telescope batch, which queues
 * another IndexBatchJob, for ever.
 */

beforeEach(function () {
    bootRealQueue($this->app);
    config(['telescope-lens.queue.connection' => 'database']);
});

afterEach(fn () => tearDownRealQueue());

/** Runs at most `$max` jobs, so a loop fails the test instead of hanging it. */
function workAtMost(int $max): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--max-jobs' => $max,
        '--sleep' => 0, '--timeout' => 0, '--memory' => 4096]);
}

it('indexes a batch without queueing another index job for its own work', function () {
    TelescopeEntryFactory::new()->type('request')->batchId('batch-loop')->content(['uri' => '/checkout', 'method' => 'GET', 'response_status' => 200, 'duration' => 10])->create();
    // As in production: queued by Lens, unrecorded, and a worker that starts out not recording.
    Telescope::withoutRecording(fn () => Bus::dispatch(new IndexBatchJob('batch-loop')));
    Telescope::$entriesQueue = [];
    Telescope::stopRecording();

    workAtMost(10);

    expect(DB::connection('testing')->table('jobs')->count())->toBe(0)
        ->and(storedEntries()->where('batch_id', '!=', 'batch-loop'))->toHaveCount(0)
        ->and(storedEntries()->firstWhere('batch_id', 'batch-loop')->search_text)->toContain('/checkout');
});

it('still records the application job that runs after an index job on the same worker', function () {
    TelescopeEntryFactory::new()->type('request')->batchId('batch-first')->content(['uri' => '/a', 'method' => 'GET', 'response_status' => 200, 'duration' => 10])->create();
    IndexBatchJob::dispatch('batch-first');
    ChildJob::dispatch()->onConnection('database');

    workAtMost(20);

    expect(DB::connection('testing')->table('jobs')->count())->toBe(0)
        ->and(storedJob(ChildJob::class)?->content['status'])->toBe('processed');
});
