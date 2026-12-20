<?php

use DevSarto\TelescopeLens\Services\Tracing\AttemptUpdate;
use DevSarto\TelescopeLens\Services\Tracing\JobTracer;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Laravel\Telescope\Telescope;

beforeEach(function () {
    Telescope::$updatesQueue = [];
    Telescope::startRecording(false);
});

afterEach(function () {
    Telescope::$updatesQueue = [];
    Telescope::stopRecording();
});

it('works out the backoff of a release whose event does not carry it, as on Laravel 11', function (string $backoff, int $attempt, int $expected) {
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('payload')->andReturn(['telescope_uuid' => 'job-entry-uuid']);
    $job->shouldReceive('attempts')->andReturn($attempt);
    $job->shouldReceive('backoff')->andReturn($backoff);

    event(new JobProcessing('database', $job));
    event(new JobExceptionOccurred('database', $job, new RuntimeException('Rate limited')));
    event(new JobReleasedAfterException('database', $job));   // Laravel 11: no backoff argument

    $update = collect(Telescope::$updatesQueue)->first(fn ($u) => $u instanceof AttemptUpdate);

    expect($update)->not->toBeNull()
        ->and($update->changes["lens_attempt_{$attempt}"])->toMatchArray([
            'outcome' => 'released', 'exception' => RuntimeException::class, 'backoff_s' => $expected,
        ]);
})->with([
    'one backoff'          => ['30', 1, 30],
    'steps, second try'    => ['10,20,40', 2, 20],
    'steps, past the last' => ['10,20', 3, 20],
]);

it('reads the worker\'s --backoff from its command line', function (array $argv, ?string $expected) {
    expect(JobTracer::workerBackoff($argv))->toBe($expected);
})->with([
    'queue:work, --backoff=10'      => [['artisan', 'queue:work', 'redis', '--backoff=10'], '10'],
    'queue:work, --backoff 5,15'    => [['artisan', 'queue:work', '--backoff', '5,15'], '5,15'],
    'queue:work, not given'         => [['artisan', 'queue:work', '--tries=3'], '0'],
    'horizon:work'                  => [['artisan', 'horizon:work', 'redis', '--backoff=7'], '7'],
    'not a worker'                  => [['vendor/bin/pest', '--backoff=10'], null],
]);

it('takes the worker\'s --backoff on Laravel 11 when the job has none of its own', function () {
    $argv            = $_SERVER['argv'] ?? null;
    $_SERVER['argv'] = ['artisan', 'queue:work', 'database', '--backoff=10,45'];

    try {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('payload')->andReturn(['telescope_uuid' => 'job-entry-uuid']);
        $job->shouldReceive('attempts')->andReturn(2);
        $job->shouldReceive('backoff')->andReturn(null);

        event(new JobProcessing('database', $job));
        event(new JobReleasedAfterException('database', $job));
    } finally {
        $_SERVER['argv'] = $argv;
    }

    $update = collect(Telescope::$updatesQueue)->first(fn ($u) => $u instanceof AttemptUpdate);
    expect($update->changes['lens_attempt_2'])->toHaveKey('backoff_s', 45);
});

it('leaves the backoff unknown outside a worker when the job has none of its own', function () {
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('payload')->andReturn(['telescope_uuid' => 'job-entry-uuid']);
    $job->shouldReceive('attempts')->andReturn(1);
    $job->shouldReceive('backoff')->andReturn(null);

    event(new JobProcessing('database', $job));
    event(new JobReleasedAfterException('database', $job));

    $update = collect(Telescope::$updatesQueue)->first(fn ($u) => $u instanceof AttemptUpdate);
    expect($update->changes['lens_attempt_1'])->toHaveKey('outcome', 'released')->not->toHaveKey('backoff_s');
});
