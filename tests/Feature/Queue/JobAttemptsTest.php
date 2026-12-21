<?php

require_once __DIR__ . '/WorkerHarness.php';

use DevSarto\TelescopeLens\Support\JobContent;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ChildJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FailingJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FlakyJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\StubbornJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;

/*
 * A job's attempts where the plain path does not go: retried by hand after it failed, tried
 * more often than a job keeps attempts, run by a worker that handles one job and exits, queued
 * long before it ran, and ended inside a transaction of the application's.
 */

beforeEach(function () {
    bootRealQueue($this->app);
    config(['telescope-lens.performance.enabled' => true]);
    $this->freezeTime();
});

afterEach(fn () => tearDownRealQueue());

function queueAttempts(Closure $dispatch): void
{
    Telescope::startRecording(false);
    $dispatch();
    Telescope::store(app(EntriesRepository::class));
}

/** @return array<string, mixed> the job's row on the Jobs page */
function jobRow(string $class, int $hours = 24): array
{
    return collect(test()->getJson("/telescope-lens/jobs?hours={$hours}")->assertOk()->json('jobs'))->firstWhere('name', $class);
}

/** @return \Illuminate\Support\Collection<int, array<string, mixed>> the job's runs, by attempt */
function jobRunsOf(string $class, array $query = []): \Illuminate\Support\Collection
{
    return collect(test()->getJson('/telescope-lens/jobs/runs?' . http_build_query(['name' => $class] + $query))->assertOk()->json('runs'))->keyBy('attempt');
}

it('numbers a retried job\'s attempts on from the ones it made, and counts its wait from the retry', function () {
    queueAttempts(fn () => FailingJob::dispatch()->onConnection('database'));
    $this->travel(2)->seconds();
    workUntilEmpty();

    $job   = storedJob(FailingJob::class);
    $first = $job->content['lens_attempt_1'];
    $ranIn = taggedRuns($job->uuid);

    $this->travel(2)->days();
    Artisan::call('queue:retry', ['id' => ['all']]);
    $this->travel(3)->seconds();
    workUntilEmpty();

    $after = storedJob(FailingJob::class)->content;

    // The first failure is still what it was, and the retry is the job's second attempt, in a batch of its own.
    expect($after['lens_attempt_1'])->toBe($first)
        ->and($after['lens_attempt_2'])->toMatchArray(['attempt' => 2, 'outcome' => 'failed'])
        ->and($after['lens_attempt_2']['wait_ms'])->toBeGreaterThanOrEqual(3000)->toBeLessThan(10000)
        ->and(taggedRuns($job->uuid))->toHaveKeys([1, 2])
        ->and(taggedRuns($job->uuid)[1])->toBe($ranIn[1])
        ->and(taggedRuns($job->uuid)[2])->not->toBe($ranIn[1])
        ->and(DB::connection('testing')->table('telescope_entries_tags')->where('tag', 'lens:job:' . $job->uuid . ':1')->count())->toBe(1);

    // Two days on the failed-jobs table are not two days on the queue.
    expect(jobRow(FailingJob::class, 72))->toMatchArray(['attempts' => 2, 'failed' => 2])
        ->and(jobRow(FailingJob::class, 72)['wait_p95'])->toBeLessThan(10000)
        ->and(jobRunsOf(FailingJob::class, ['hours' => 72])->keys()->sort()->values()->all())->toBe([1, 2]);
});

it('numbers on again when a job is retried a second time', function () {
    queueAttempts(fn () => FailingJob::dispatch()->onConnection('database'));
    workUntilEmpty();
    foreach ([1, 2] as $retry) {
        Artisan::call('queue:retry', ['id' => ['all']]);
        workUntilEmpty();
    }

    expect(array_column(JobContent::attempts(storedJob(FailingJob::class)->content), 'outcome', 'attempt'))
        ->toBe([1 => 'failed', 2 => 'failed', 3 => 'failed']);
});

/**
 * Pushes the job that failed last back onto its queue as Horizon's Retry does (its
 * RetryFailedJob and RedisQueue::pushRaw): the stored payload under a new id, counted from no
 * attempts, marked with the failure it retries and with when it was pushed. No event is fired.
 */
function retryAsHorizonDoes(): void
{
    $failed  = DB::connection('testing')->table('failed_jobs')->orderByDesc('id')->first();
    $id      = (string) Str::uuid();
    $payload = array_merge(json_decode($failed->payload, true), [
        'id'         => $id,
        'uuid'       => $id,
        'attempts'   => 0,
        'retry_of'   => $failed->uuid,
        'retryUntil' => null,
        'pushedAt'   => now()->format('U.u'),   // Horizon reads the clock; the tests move Carbon's
    ]);

    app('queue')->connection($failed->connection)->pushRaw(json_encode($payload), $failed->queue);
}

it('numbers a job on when Horizon retries it, which fires no retry event', function () {
    queueAttempts(fn () => FailingJob::dispatch()->onConnection('database'));
    workUntilEmpty();

    $job   = storedJob(FailingJob::class);
    $first = $job->content['lens_attempt_1'];

    $this->travel(2)->days();
    retryAsHorizonDoes();
    $this->travel(3)->seconds();
    workUntilEmpty();
    retryAsHorizonDoes();
    workUntilEmpty();

    $after = storedJob(FailingJob::class)->content;
    $runs  = taggedRuns($job->uuid);

    expect($after['lens_attempt_1'])->toBe($first)
        ->and(array_column(JobContent::attempts($after), 'outcome', 'attempt'))->toBe([1 => 'failed', 2 => 'failed', 3 => 'failed'])
        // Waited since Horizon pushed it, not since it was first dispatched two days before.
        ->and($after['lens_attempt_2']['wait_ms'])->toBeGreaterThanOrEqual(3000)->toBeLessThan(10000)
        ->and($runs)->toHaveKeys([1, 2, 3])
        ->and(array_unique($runs))->toHaveCount(3)
        ->and(jobRow(FailingJob::class, 72))->toMatchArray(['attempts' => 3, 'failed' => 3]);

    // Reading the job's entry to number it is not one of the job's own queries.
    $read = storedEntries('query')->filter(fn ($query) => str_contains($query->content['sql'] ?? '', 'telescope_entries'));
    expect($read)->toBeEmpty();
});

it('numbers every attempt of a Horizon retry on, not only its first', function () {
    queueAttempts(fn () => StubbornJob::dispatch()->onConnection('database'));
    foreach (range(1, 12) as $attempt) {
        workUntilEmpty();
    }
    retryAsHorizonDoes();
    foreach (range(1, 12) as $attempt) {
        workUntilEmpty();
    }

    $content = storedJob(StubbornJob::class)->content;

    expect(JobContent::lastAttempt($content))->toBe(24)
        ->and($content[JobContent::LAST_ATTEMPT])->toMatchArray(['attempt' => 24, 'outcome' => 'failed'])
        ->and(array_column(JobContent::attempts($content), 'attempt'))->toBe([...range(1, JobContent::MAX_ATTEMPTS), 24])
        ->and(jobRow(StubbornJob::class))->toMatchArray(['attempts' => 24, 'failed' => 2, 'retried' => 22]);
});

it('keeps how a job ended when it was tried more often than a job keeps attempts', function () {
    queueAttempts(fn () => StubbornJob::dispatch()->onConnection('database'));
    foreach (range(1, 12) as $attempt) {
        workUntilEmpty();
    }

    $runs = jobRunsOf(StubbornJob::class);

    expect(jobRow(StubbornJob::class))->toMatchArray(['attempts' => 12, 'failed' => 1, 'retried' => 11])
        // The first ten, and the one that failed for good; the eleventh was replaced by it.
        ->and($runs->keys()->sort()->values()->all())->toBe([...range(1, JobContent::MAX_ATTEMPTS), 12])
        ->and($runs[12])->toMatchArray(['outcome' => 'failed', 'message' => 'Still down'])
        ->and($runs[12]['entry']['run_batch_id'])->toBe(taggedRuns(storedJob(StubbornJob::class)->uuid)[12])
        ->and(jobRunsOf(StubbornJob::class, ['outcome' => 'failed'])->keys()->all())->toBe([12]);
});

it('tags a released attempt\'s batch when the worker handles one job and exits, as queue:listen runs them', function () {
    queueAttempts(fn () => FlakyJob::dispatch()->onConnection('database'));
    workOnce();
    $this->app->terminate();   // the worker's process ends

    $job = storedJob(FlakyJob::class);

    expect($job->content['lens_attempt_1'])->toMatchArray(['outcome' => 'released'])
        ->and(taggedRuns($job->uuid))->toHaveKey(1)
        ->and(jobRunsOf(FlakyJob::class)[1]['entry']['run_batch_id'])->toBe(taggedRuns($job->uuid)[1]);
});

it('lists a failure in the period it happened in, however long before the job was queued', function () {
    queueAttempts(fn () => FailingJob::dispatch()->onConnection('database')->delay(now()->addHours(30)));
    $this->travel(31)->hours();
    workUntilEmpty();

    // Counted today, so listed today: the count and the list cover the same hours.
    expect(jobRow(FailingJob::class)['failed'])->toBe(1)
        ->and(jobRunsOf(FailingJob::class)->pluck('outcome')->all())->toBe(['failed']);

    $this->travel(2)->days();
    expect(jobRunsOf(FailingJob::class))->toBeEmpty();
});

it('lists a job\'s failures however many of its jobs ran after them', function () {
    queueAttempts(fn () => FailingJob::dispatch()->onConnection('database'));
    workUntilEmpty();
    queueAttempts(function () {
        foreach (range(1, 3) as $i) {
            ChildJob::dispatch()->onConnection('database');
        }
    });
    DB::connection('testing')->table('telescope_entries_tags')->insert(
        storedEntries('job')->filter(fn ($job) => $job->content['name'] === ChildJob::class)
            ->map(fn ($job) => ['entry_uuid' => $job->uuid, 'tag' => 'lens:job-class:' . FailingJob::class])->values()->all()
    );
    workUntilEmpty();

    // Three later jobs under the same class tag: the latest two are not the failure, the failed ones are.
    $latest = $this->getJson('/telescope-lens/jobs/runs?' . http_build_query(['name' => FailingJob::class, 'limit' => 2]))->json('runs');
    $failed = $this->getJson('/telescope-lens/jobs/runs?' . http_build_query(['name' => FailingJob::class, 'limit' => 2, 'outcome' => 'failed']))->json();

    expect(array_column($latest, 'outcome'))->toBe(['processed', 'processed'])
        ->and(array_column($failed['runs'], 'outcome'))->toBe(['failed'])
        ->and($failed['outcome'])->toBe('failed');
});

it('records a queue by its name when the worker is handed its URL, as on SQS', function () {
    expect(JobContent::queueName('https://sqs.eu-west-1.amazonaws.com/123456789012/orders'))->toBe('orders');

    queueAttempts(fn () => ChildJob::dispatch()->onConnection('database')->onQueue('orders'));
    DB::connection('testing')->table('telescope_entries')->where('type', 'job')->get()->each(function ($job) {
        $content = json_decode($job->content, true);
        DB::connection('testing')->table('telescope_entries')->where('uuid', $job->uuid)
            ->update(['content' => json_encode(['queue' => 'https://sqs.eu-west-1.amazonaws.com/123456789012/orders'] + $content)]);
    });
    $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'orders', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

    // An entry that carries the URL is found by the name the Jobs page lists.
    expect(jobRow(ChildJob::class)['queue'])->toBe('orders')
        ->and(jobRunsOf(ChildJob::class, ['connection' => 'database', 'queue' => 'orders']))->toHaveCount(1);
});

it('leaves the application\'s transaction usable when a sync job ends in it and the jobs table is not migrated', function () {
    Schema::connection('testing')->drop('telescope_lens_jobs');
    Telescope::startRecording(false);

    // On PostgreSQL a failed statement aborts the transaction it runs in: the next query would fail.
    $count = DB::connection('testing')->transaction(function () {
        ChildJob::dispatch();   // queue.default is sync: the job runs here, inside the transaction

        return DB::connection('testing')->table('telescope_entries')->count();
    });

    expect($count)->toBeInt();
});

it('counts a sync job that ends inside a transaction once the jobs table is there', function () {
    Telescope::startRecording(false);

    DB::connection('testing')->transaction(fn () => ChildJob::dispatch());

    expect(DB::connection('testing')->table('telescope_lens_jobs')->where('name', ChildJob::class)->value('attempts'))->toBe(1);
});
