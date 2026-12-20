<?php

require_once __DIR__ . '/WorkerHarness.php';

use DevSarto\TelescopeLens\Mcp\ToolRegistry;
use DevSarto\TelescopeLens\Services\Tracing\JobCorrelation;
use DevSarto\TelescopeLens\Support\JobContent;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ChildJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FailingJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FlakyJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ParentJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ReleasingParentJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ReportingParentJob;
use DevSarto\TelescopeLens\Traits\GeneratesSearchText;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;

/*
 * Real queue workers: Telescope's provider and watchers, the database queue driver, and
 * `queue:work --once` per attempt, so every queue and Telescope event fires as deployed.
 */

beforeEach(function () {
    bootRealQueue($this->app);
    Route::get('/checkout', function () {
        ParentJob::dispatch()->onConnection('database');

        return 'ok';
    });
});

afterEach(fn () => tearDownRealQueue());

/** Queues from outside a request, then stores, as the command or request that queued it would on exit. */
function queueFromApp(Closure $dispatch): void
{
    Telescope::startRecording(false);
    $dispatch();
    Telescope::store(app(EntriesRepository::class));
}

/** The batches tagged as the job's runs, by attempt. @return array<int, string> */
function taggedBatches(string $jobUuid): array
{
    return app(JobCorrelation::class)->runsOf($jobUuid);
}

it('follows a request to its job and the job it queued, across workers, from the worker batch alone', function () {
    $this->get('/checkout')->assertOk();
    workOnce();
    workOnce();

    $request = storedEntries('request')->sole();
    $parent  = storedJob(ParentJob::class);
    $child   = storedJob(ChildJob::class);
    $workerOfParent = $parent->content['updated_batch_id'];
    $workerOfChild  = $child->content['updated_batch_id'];

    // Telescope's own links, as they are: queued in the request, the child queued in the parent's run.
    expect($parent->batch_id)->toBe($request->batch_id)
        ->and($child->batch_id)->toBe($workerOfParent)
        ->and($workerOfChild)->not->toBe($workerOfParent)
        // Lens's: each run names its job.
        ->and(taggedBatches($parent->uuid))->toBe([1 => $workerOfParent])
        ->and(taggedBatches($child->uuid))->toBe([1 => $workerOfChild]);

    // Only the child's worker batch is given: the request that started it all is found.
    $sequence = $this->getJson('/telescope-lens/sequence?batch_id=' . $workerOfChild)->assertOk();

    expect($sequence->json('dispatch_batch_id'))->toBe($workerOfParent)
        ->and($sequence->json('entries.0.is_root_trigger'))->toBeTrue()
        ->and($sequence->json('entries.0.type'))->toBe('request')
        ->and($sequence->json('entries.0.uuid'))->toBe($request->uuid)
        ->and($sequence->json('parent_jobs'))->toBe([['uuid' => $parent->uuid, 'name' => ParentJob::class]])
        ->and($sequence->json('job.uuid'))->toBe($child->uuid)
        ->and($sequence->json('job.attempt'))->toBe(1)
        ->and($sequence->json('job.run_attempt'))->toBe(1)
        ->and($sequence->json('job.attempts.0.batch_id'))->toBe($workerOfChild)
        ->and($sequence->json('duration_measured'))->toBeTrue()
        ->and($sequence->json('duration_ms'))->toBe($child->content['duration'])
        ->and(collect($sequence->json('entries'))->pluck('content.sql')->filter()->implode(' '))->toContain("select 'child work'");

    $tree = $this->getJson('/telescope-lens/batch-tree?batch_id=' . $workerOfChild)->assertOk();
    expect($tree->json('primary.uuid'))->toBe($request->uuid);

    // Explain and AI explain get the same context from the batch id the timeline sends.
    config(['telescope-lens.llm.driver' => '']);
    $digest = $this->postJson("/telescope-lens/batches/{$workerOfChild}/ai-explain")->assertOk()->json('digest');
    expect($digest['primary'])->toMatchArray(['kind' => 'request', 'uri' => '/checkout'])
        ->and($digest['job'])->toMatchArray(['name' => ChildJob::class, 'status' => 'processed', 'attempt' => 1, 'queued_by' => [ParentJob::class]])
        ->and($digest['duration_ms'])->toBe($child->content['duration']);

    $explain = $this->getJson("/telescope-lens/batches/{$workerOfChild}/explain")->assertOk();
    expect($explain->json('primary_type'))->toBe('request')
        ->and($explain->json('duration_ms'))->toEqual($child->content['duration']);

    // The MCP tools, by the worker batch or by the job.
    foreach ([['batch_id' => $workerOfChild], ['job_uuid' => $child->uuid]] as $input) {
        expect(app(ToolRegistry::class)->handle('get_sequence', $input))
            ->toContain('Job: ' . ChildJob::class . ' [processed] on database/default | attempt 1')
            ->toContain('Queued by jobs: ' . ParentJob::class)
            ->toContain('Triggered by the entry marked [1] below')
            ->toContain('[1] +0ms  REQUEST');
    }
});

it('times the wait from when a job was queued, less its delay', function () {
    $this->freezeTime();
    queueFromApp(fn () => ChildJob::dispatch()->onConnection('database')->delay(60));

    workOnce();
    expect(storedJob(ChildJob::class)->content)->not->toHaveKey('attempt');   // not due yet

    $this->travel(65)->seconds();
    workOnce();

    $job = storedJob(ChildJob::class)->content;
    expect($job['attempt'])->toBe(1)
        ->and($job['lens_attempt_1'])->toMatchArray(['attempt' => 1, 'outcome' => 'processed', 'wait_ms' => 5000.0])
        ->and(JobContent::queueWaitMs($job))->toBe(5000.0);
});

it('stores each released attempt as its own batch, as Sentry closes each attempt', function () {
    queueFromApp(function () {
        FlakyJob::dispatch()->onConnection('database');
        ChildJob::dispatch()->onConnection('database');
    });

    // One looping worker: FlakyJob attempt 1 throws and is released for 30s, then ChildJob runs.
    workUntilEmpty();

    $flaky    = storedJob(FlakyJob::class);
    $child    = storedJob(ChildJob::class);
    $childRun = $child->content['updated_batch_id'];
    $attempt1 = taggedBatches($flaky->uuid)[1] ?? null;
    $inBatch  = fn (string $batch) => storedEntries()->where('batch_id', $batch);

    // Attempt 1 has its own batch: its query and the exception the worker reported, and
    // nothing of the child's run; the child's run has nothing of it.
    expect($attempt1)->not->toBeNull()->not->toBe($childRun)
        ->and($inBatch($attempt1)->pluck('type')->unique()->sort()->values()->all())->toBe(['exception', 'query'])
        ->and($inBatch($attempt1)->pluck('content.sql')->filter()->implode(' '))->toContain("select 'flaky attempt'")->not->toContain('child work')
        ->and($inBatch($childRun)->where('type', 'exception'))->toBeEmpty()
        ->and($inBatch($childRun)->pluck('content.sql')->filter()->implode(' '))->not->toContain('flaky attempt')
        // The job waits for its retry: Telescope's link is not moved to the released run.
        ->and($flaky->content)->not->toHaveKey('updated_batch_id')
        ->and($flaky->content['lens_attempt_1'])->toMatchArray([
            'attempt' => 1, 'outcome' => 'released', 'exception' => RuntimeException::class, 'backoff_s' => 30,
        ]);

    // The released run, from its batch alone: the job, this attempt, its own time.
    $sequence = $this->getJson('/telescope-lens/sequence?batch_id=' . $attempt1)->assertOk();
    expect($sequence->json('job.uuid'))->toBe($flaky->uuid)
        ->and($sequence->json('job.run_attempt'))->toBe(1)
        ->and($sequence->json('duration_measured'))->toBeTrue()
        ->and($sequence->json('duration_ms'))->toBe($flaky->content['lens_attempt_1']['duration_ms']);

    $this->travel(40)->seconds();
    workUntilEmpty();   // FlakyJob attempt 2: succeeds

    $flaky    = storedJob(FlakyJob::class);
    $attempts = JobContent::attempts($flaky->content);
    $runs     = taggedBatches($flaky->uuid);

    expect($flaky->content['status'])->toBe('processed')
        ->and($flaky->content['attempt'])->toBe(2)
        ->and(array_keys($runs))->toBe([1, 2])
        ->and($runs[1])->toBe($attempt1)
        ->and($flaky->content['updated_batch_id'])->toBe($runs[2])
        ->and(array_column($attempts, 'outcome'))->toBe(['released', 'processed'])
        // Due again 30s after the release; picked up 40s after the worker's run that followed it.
        ->and($attempts[1]['wait_ms'])->toBeGreaterThanOrEqual(10_000.0)->toBeLessThan(10_500.0);

    $sequence = $this->getJson('/telescope-lens/sequence?batch_id=' . $runs[2])->assertOk();
    expect(array_column($sequence->json('job.attempts'), 'batch_id'))->toBe([$runs[1], $runs[2]])
        ->and($sequence->json('job.run_attempt'))->toBe(2);

    expect(app(ToolRegistry::class)->handle('get_telescope_entry', ['uuid' => $flaky->uuid]))
        ->toContain('Attempt: 2')
        ->toContain('#1 released after')
        ->toContain('(' . RuntimeException::class . '), retry in 30s')
        ->toContain('#2 processed after');
});

it('files an issue from a released attempt under the job, linked to that attempt\'s batch', function () {
    queueFromApp(fn () => ReleasingParentJob::dispatch()->onConnection('database'));

    workUntilEmpty();   // attempt 1 queues ChildJob and throws; ChildJob runs

    $job     = storedJob(ReleasingParentJob::class);
    $attempt = taggedBatches($job->uuid)[1];
    $issue   = lensIssues()->where('message', 'Warehouse API refused the batch')->sole();
    $event   = DB::connection('testing')->table('telescope_lens_issue_events')->where('issue_id', $issue->id)->sole();

    expect(storedJob(ChildJob::class)->batch_id)->toBe($attempt)
        ->and($issue->culprit)->toBe(ReleasingParentJob::class)
        ->and($event->batch_id)->toBe($attempt);
});

it('records a job that failed for good, and indexes why from the entry Telescope stored', function () {
    queueFromApp(fn () => FailingJob::dispatch()->onConnection('database'));

    workUntilEmpty();

    $failed = storedJob(FailingJob::class);
    $run    = $failed->content['updated_batch_id'];

    // The exception the worker reported after the failure is stored with the failed run.
    expect(storedEntries('exception')->where('batch_id', $run)->pluck('content.message')->all())->toBe(['Card processor unreachable'])
        ->and($failed->content['status'])->toBe('failed')
        ->and($failed->content['exception']['message'])->toBe('Card processor unreachable')
        ->and($failed->content['attempt'])->toBe(1)
        ->and($failed->content['lens_attempt_1'])->toMatchArray(['outcome' => 'failed', 'exception' => RuntimeException::class])
        ->and(DB::connection('testing')->table('failed_jobs')->count())->toBe(1)
        ->and(taggedBatches($failed->uuid))->toBe([1 => $failed->content['updated_batch_id']]);

    $text = (new class {
        use GeneratesSearchText;

        public function generate(object $entry): string
        {
            return $this->generateSearchText($entry);
        }
    })->generate((object) ['type' => 'job', 'content' => json_encode($failed->content)]);

    expect($text)->toContain('Failing Job')->toContain('failed')->toContain('exception=Card processor unreachable');
});

it('files an issue reported in a worker under the job that ran, live and when replayed', function () {
    queueFromApp(fn () => ReportingParentJob::dispatch()->onConnection('database'));

    workOnce();

    $live = lensIssues()->where('message', 'Stock sync skipped 3 items')->sole();
    expect($live->culprit)->toBe(ReportingParentJob::class);

    // Replayed from Telescope's tables, where the worker's batch holds the job it queued.
    DB::connection('testing')->table('telescope_lens_issue_events')->delete();
    lensIssues()->delete();
    Artisan::call('telescope-lens:issues:backfill');

    expect(storedJob(ChildJob::class)->batch_id)->toBe(storedEntries('exception')->sole()->batch_id)
        ->and(lensIssues()->where('message', 'Stock sync skipped 3 items')->sole()->culprit)->toBe(ReportingParentJob::class);
});

/*
 * A timeout ends with the worker killing its own process (SIGKILL), which would end the test
 * run too. So a real job is taken off the database queue and given the events the worker's
 * timeout handler gives it, in its order; Telescope's listeners and storage are the real ones.
 */
function timeOut(bool $failsForGood): object
{
    queueFromApp(fn () => ChildJob::dispatch()->onConnection('database'));
    $job = app('queue')->connection('database')->pop();

    event(new JobProcessing('database', $job));
    DB::connection('testing')->select("select 'slow carrier call'");
    if ($failsForGood) {
        $job->fail(new TimeoutExceededException('ChildJob has timed out.'));   // fires JobFailed
    }
    event(new JobTimedOut('database', $job));
    event(new WorkerStopping(12));                                            // kill()

    return storedJob(ChildJob::class);
}

it('stores an attempt that timed out, which the worker kills itself after', function () {
    $job = timeOut(failsForGood: false);
    $run = taggedBatches($job->uuid)[1] ?? null;

    expect($run)->not->toBeNull()
        ->and(storedEntries('query')->where('batch_id', $run)->pluck('content.sql')->implode(' '))->toContain('slow carrier call')
        ->and($job->content['lens_attempt_1'])->toMatchArray(['outcome' => 'timed_out', 'exception' => TimeoutExceededException::class])
        ->and($job->content)->not->toHaveKey('updated_batch_id')   // it will be tried again
        ->and(Telescope::isRecording())->toBeFalse();
});

it('stores a final timeout as the failed run, with what the attempt recorded', function () {
    $job = timeOut(failsForGood: true);
    $run = $job->content['updated_batch_id'];

    expect(taggedBatches($job->uuid))->toBe([1 => $run])
        ->and(storedEntries('query')->where('batch_id', $run)->pluck('content.sql')->implode(' '))->toContain('slow carrier call')
        ->and($job->content['status'])->toBe('failed')
        ->and($job->content['lens_attempt_1'])->toMatchArray(['outcome' => 'failed', 'exception' => TimeoutExceededException::class]);
});
