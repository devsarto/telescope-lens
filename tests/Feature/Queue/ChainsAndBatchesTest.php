<?php

require_once __DIR__ . '/WorkerHarness.php';

use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\BatchedJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ChildJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FlakyJob;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/*
 * Chains and Bus batches on a real worker. A chain's next job is queued by the worker at the
 * end of the job before it, so it is stored in that job's run; a batch's jobs are all queued
 * by whatever dispatched the batch, next to Telescope's `batch` entry.
 */

beforeEach(function () {
    bootRealQueue($this->app);

    config(['queue.batching' => ['database' => 'testing', 'table' => 'job_batches']]);
    $schema = Schema::connection('testing');
    $schema->dropIfExists('job_batches');
    $schema->create('job_batches', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('name');
        $table->integer('total_jobs');
        $table->integer('pending_jobs');
        $table->integer('failed_jobs');
        $table->longText('failed_job_ids');
        $table->mediumText('options')->nullable();
        $table->integer('cancelled_at')->nullable();
        $table->integer('created_at');
        $table->integer('finished_at')->nullable();
    });
});

afterEach(fn () => tearDownRealQueue());

/** The timeline of a job's last run, from its batch id alone. */
function runSequence(object $job): \Illuminate\Testing\TestResponse
{
    return test()->getJson('/telescope-lens/sequence?batch_id=' . $job->content['updated_batch_id'])->assertOk();
}

it('follows a chain back through the job before it to the request that started it', function () {
    Route::get('/import', function () {
        Bus::chain([new ChildJob, new BatchedJob(1)])->onConnection('database')->dispatch();

        return 'ok';
    });

    $this->get('/import')->assertOk();
    workUntilEmpty();

    $request = storedEntries('request')->sole();
    $first   = storedJob(ChildJob::class);
    $next    = storedJob(BatchedJob::class);

    // The worker queued the next link in the first job's run.
    expect($first->batch_id)->toBe($request->batch_id)
        ->and($next->batch_id)->toBe($first->content['updated_batch_id'])
        ->and($next->content['status'])->toBe('processed');

    $sequence = runSequence($next);
    expect($sequence->json('parent_jobs'))->toBe([['uuid' => $first->uuid, 'name' => ChildJob::class]])
        ->and($sequence->json('entries.0.uuid'))->toBe($request->uuid)
        ->and($sequence->json('entries.0.is_root_trigger'))->toBeTrue()
        ->and($sequence->json('job.uuid'))->toBe($next->uuid);
});

it('does not continue a chain past a link that is released, until it succeeds', function () {
    Route::get('/import', function () {
        Bus::chain([new FlakyJob, new ChildJob])->onConnection('database')->dispatch();

        return 'ok';
    });

    $this->get('/import')->assertOk();
    workUntilEmpty();                       // FlakyJob attempt 1: released, ChildJob not queued yet
    expect(storedJob(ChildJob::class))->toBeNull();

    $this->travel(40)->seconds();
    workUntilEmpty();                       // attempt 2 succeeds and queues ChildJob, which runs

    $flaky = storedJob(FlakyJob::class);
    $child = storedJob(ChildJob::class);
    $runs  = app(\DevSarto\TelescopeLens\Services\Tracing\JobCorrelation::class)->runsOf($flaky->uuid);

    // Queued by the attempt that succeeded, not the one released.
    expect($child->batch_id)->toBe($runs[2])
        ->and(runSequence($child)->json('parent_jobs.0.uuid'))->toBe($flaky->uuid);
});

it('follows each job of a Bus batch to the request that dispatched the batch', function () {
    Route::get('/export', function () {
        Bus::batch([new BatchedJob(1), new BatchedJob(2)])->onConnection('database')->name('Monthly export')->dispatch();

        return 'ok';
    });

    $this->get('/export')->assertOk();
    workUntilEmpty();

    $request = storedEntries('request')->sole();
    $batch   = storedEntries('batch')->sole();
    $jobs    = storedEntries('job')->filter(fn ($job) => $job->content['name'] === BatchedJob::class)->values();

    expect($batch->batch_id)->toBe($request->batch_id)
        ->and($batch->content['name'])->toBe('Monthly export')
        ->and($jobs)->toHaveCount(2)
        ->and($jobs->pluck('content.status')->all())->toBe(['processed', 'processed'])
        ->and($jobs->pluck('batch_id')->unique()->all())->toBe([$request->batch_id])
        ->and($jobs->pluck('content.updated_batch_id')->unique())->toHaveCount(2);   // a run each

    foreach ($jobs as $job) {
        $sequence = runSequence($job);
        expect($sequence->json('entries.0.uuid'))->toBe($request->uuid)
            ->and($sequence->json('parent_jobs'))->toBe([])
            ->and($sequence->json('job.uuid'))->toBe($job->uuid)
            ->and(collect($sequence->json('entries'))->pluck('content.sql')->filter()->implode(' '))->toContain("batch part {$job->content['data']['part']}");
    }

    // Explore lists each run as its job.
    $rows = collect($this->getJson('/telescope-lens/entries?index_only=1')->json('entries'));
    expect($rows->whereNotNull('run_batch_id')->pluck('uuid')->sort()->values()->all())->toBe($jobs->pluck('uuid')->sort()->values()->all());
});
