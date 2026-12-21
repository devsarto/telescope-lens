<?php

require_once __DIR__ . '/WorkerHarness.php';

use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ChildJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FailingJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
 * A sync job runs inside its caller and Telescope stores what it did in the caller's batch.
 * Lens puts a span around it, so the caller's timeline shows the job with its own entries
 * under it, apart from the caller's.
 */

beforeEach(function () {
    bootRealQueue($this->app);
    config(['telescope-lens.performance.enabled' => true]);

    Route::get('/invoice', function () {
        DB::connection('testing')->select("select 'load order'");
        ChildJob::dispatchSync();

        return 'ok';
    });
    Route::get('/charge', function () {
        try {
            FailingJob::dispatchSync();
        } catch (RuntimeException) {
        }

        return 'ok';
    });
});

afterEach(fn () => tearDownRealQueue());

it('shows a sync job in its caller\'s timeline as a span holding what it ran', function () {
    $this->get('/invoice')->assertOk();

    $request = storedEntries('request')->sole();
    $span    = storedEntries('span')->sole();
    $inside  = storedEntries()->whereIn('uuid', $span->content['children']);

    expect($span->batch_id)->toBe($request->batch_id)
        ->and($span->content)->toMatchArray(['name' => ChildJob::class, 'status' => 'ok'])
        ->and($span->content['attributes'])->toMatchArray(['job' => 'sync', 'job_uuid' => storedJob(ChildJob::class)->uuid])
        ->and($inside->pluck('content.sql')->filter()->implode(' '))->toContain('child work')->not->toContain('load order');

    $timeline = collect($this->getJson('/telescope-lens/sequence?batch_id=' . $request->batch_id)->assertOk()->json('entries'));
    expect($timeline->firstWhere('type', 'span')['content']['name'])->toBe(ChildJob::class);
});

it('marks the span of a sync job that failed', function () {
    $this->get('/charge')->assertOk();

    expect(storedEntries('span')->sole()->content)->toMatchArray([
        'name' => FailingJob::class, 'status' => 'error', 'exception' => RuntimeException::class,
    ]);
});

it('opens a sync job\'s run on its caller\'s timeline from the Jobs page', function () {
    $this->get('/invoice')->assertOk();

    $run = $this->getJson('/telescope-lens/jobs/runs?name=' . urlencode(ChildJob::class))->assertOk()->json('runs.0');
    expect($run)->toMatchArray(['attempt' => 1, 'outcome' => 'processed', 'wait_ms' => null])
        ->and($run['entry']['run_batch_id'])->toBe(storedEntries('request')->sole()->batch_id);
});
