<?php

require_once __DIR__ . '/WorkerHarness.php';

use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ChildJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FailingJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FlakyJob;
use Illuminate\Support\Facades\DB;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;

/*
 * The Jobs page reads an hourly rollup that JobTracer writes once per attempt. Real workers,
 * so the attempts end the way they do in production: done, released, failed for good.
 */

beforeEach(function () {
    bootRealQueue($this->app);
    config(['telescope-lens.performance.enabled' => true]);
    $this->freezeTime();
});

afterEach(fn () => tearDownRealQueue());

function queueJobs(Closure $dispatch): void
{
    Telescope::startRecording(false);
    $dispatch();
    Telescope::store(app(EntriesRepository::class));
}

/** @return array<string, array<string, mixed>> the page's jobs, by short name */
function jobsPage(): array
{
    return collect(test()->getJson('/telescope-lens/jobs?hours=24')->assertOk()->json('jobs'))
        ->keyBy(fn (array $job) => class_basename($job['name']))->all();
}

it('counts every attempt by how it ended, with run times and queue waits', function () {
    queueJobs(function () {
        ChildJob::dispatch()->onConnection('database');
        ChildJob::dispatch()->onConnection('database');
        FlakyJob::dispatch()->onConnection('database');
        FailingJob::dispatch()->onConnection('database');
    });

    $this->travel(3)->seconds();        // each job waits 3 s on the queue
    workUntilEmpty();                    // two ChildJobs done, FlakyJob released, FailingJob failed
    $this->travel(40)->seconds();        // past FlakyJob's 30 s backoff
    workUntilEmpty();                    // FlakyJob's second attempt succeeds

    $page = jobsPage();

    expect($page['ChildJob'])->toMatchArray([
        'connection' => 'database', 'queue' => 'default',
        'attempts' => 2, 'processed' => 2, 'failed' => 0, 'retried' => 0, 'failure_rate' => 0,
        'waits' => 2, 'avg_wait_ms' => 3000, 'max_wait_ms' => 3000,
    ])
        // Estimated from the histogram, within the bucket the waits fell in (2–3 s).
        ->and($page['ChildJob']['wait_p95'])->toBeGreaterThan(2000)->toBeLessThanOrEqual(3000)
        ->and($page['FlakyJob'])->toMatchArray(['attempts' => 2, 'processed' => 1, 'released' => 1, 'retried' => 1, 'failed' => 0, 'waits' => 1])
        ->and($page['FailingJob'])->toMatchArray(['attempts' => 1, 'failed' => 1, 'failure_rate' => 100])
        ->and($page['ChildJob']['p95'])->toBeLessThanOrEqual($page['ChildJob']['max_ms'] ?: 25);

    $summary = $this->getJson('/telescope-lens/jobs')->json('summary');
    expect($summary)->toMatchArray(['jobs' => 3, 'attempts' => 5, 'processed' => 3, 'failed' => 1, 'released' => 1, 'failure_rate' => 25, 'waits' => 4]);
});

it('counts a sync job, which runs in its caller and does not wait on a queue', function () {
    Telescope::startRecording(false);
    ChildJob::dispatchSync();

    expect(jobsPage()['ChildJob'])->toMatchArray([
        'connection' => 'sync', 'attempts' => 1, 'processed' => 1, 'waits' => 0, 'wait_p50' => null, 'max_wait_ms' => null,
    ]);
});

it('records nothing with performance recording off, and says so', function () {
    config(['telescope-lens.performance.enabled' => false]);
    queueJobs(fn () => ChildJob::dispatch()->onConnection('database'));
    workUntilEmpty();

    expect(DB::connection('testing')->table('telescope_lens_jobs')->count())->toBe(0)
        ->and($this->getJson('/telescope-lens/jobs')->json())->toMatchArray(['enabled' => false, 'jobs' => []]);
});

it('keeps its own writes out of the job\'s run', function () {
    queueJobs(fn () => ChildJob::dispatch()->onConnection('database'));
    workUntilEmpty();

    $run = storedJob(ChildJob::class)->content['updated_batch_id'];
    expect(storedEntries('query')->where('batch_id', $run)->pluck('content.sql')->implode(' '))->not->toContain('telescope_lens_jobs');
});

it('lists the runs behind a job\'s numbers, each opening its own attempt', function () {
    queueJobs(function () {
        FlakyJob::dispatch()->onConnection('database');
        ChildJob::dispatch()->onConnection('database');
    });
    workUntilEmpty();
    $this->travel(40)->seconds();
    workUntilEmpty();

    $flaky = storedJob(FlakyJob::class);
    $runs  = taggedRuns($flaky->uuid);

    expect(tagsOf($flaky->uuid))->toContain('lens:job-class:' . FlakyJob::class);

    $page = $this->getJson('/telescope-lens/jobs/runs?name=' . urlencode(FlakyJob::class))->assertOk();
    expect($page->json('jobs'))->toBe(1)
        ->and(collect($page->json('runs'))->map(fn ($r) => [$r['attempt'], $r['outcome'], $r['entry']['run_batch_id'], $r['entry']['uuid']])->all())->toBe([
            [2, 'processed', $runs[2], $flaky->uuid],
            [1, 'released', $runs[1], $flaky->uuid],
        ])
        ->and($page->json('runs.1.exception'))->toBe(RuntimeException::class)
        ->and($page->json('runs.0.wait_ms'))->toBeGreaterThan(9000.0);   // released + 30 s backoff, run 40 s later

    $this->getJson('/telescope-lens/jobs/runs')->assertStatus(422);
});

it('lists a failed run with why it failed', function () {
    queueJobs(fn () => FailingJob::dispatch()->onConnection('database'));
    workUntilEmpty();

    expect($this->getJson('/telescope-lens/jobs/runs?name=' . urlencode(FailingJob::class))->json('runs.0'))
        ->toMatchArray(['attempt' => 1, 'outcome' => 'failed', 'message' => 'Card processor unreachable']);
});

it('lists failing jobs first, with when each last failed', function () {
    queueJobs(function () {
        foreach (range(1, 3) as $i) {
            ChildJob::dispatch()->onConnection('database');
        }
        FailingJob::dispatch()->onConnection('database');
    });
    workUntilEmpty();

    $jobs = $this->getJson('/telescope-lens/jobs')->json('jobs');

    expect(array_column($jobs, 'name'))->toBe([FailingJob::class, ChildJob::class])
        ->and($jobs[0]['last_failed_at'])->toBe(now()->startOfHour()->toIso8601String())
        ->and($jobs[1]['last_failed_at'])->toBeNull();
});

it('links a failed run to the issue its exception was grouped into', function () {
    queueJobs(fn () => FailingJob::dispatch()->onConnection('database'));
    workUntilEmpty();

    $issue = lensIssues()->where('exception_class', RuntimeException::class)->sole();

    expect($this->getJson('/telescope-lens/jobs/runs?name=' . urlencode(FailingJob::class))->json('runs.0.issue'))
        ->toMatchArray(['id' => (int) $issue->id, 'status' => 'unresolved']);
});

it('lists the runs of one queue of a job that runs on several', function () {
    queueJobs(function () {
        ChildJob::dispatch()->onConnection('database')->onQueue('reports');
        ChildJob::dispatch()->onConnection('database');
    });
    // --memory: a test process holds more than a worker's default 128 MB, which would stop it after one job.
    $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'reports,default', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

    $runs = fn (string $queue) => $this->getJson('/telescope-lens/jobs/runs?' . http_build_query(['name' => ChildJob::class, 'connection' => 'database', 'queue' => $queue]))->json('jobs');

    expect($runs('reports'))->toBe(1)->and($runs('default'))->toBe(1)
        ->and($this->getJson('/telescope-lens/jobs/runs?name=' . urlencode(ChildJob::class))->json('jobs'))->toBe(2);
});
