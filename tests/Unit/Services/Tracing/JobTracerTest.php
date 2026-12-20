<?php

use DevSarto\TelescopeLens\Services\Tracing\AttemptUpdate;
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

it('leaves the backoff unknown when the job has none of its own', function () {
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('payload')->andReturn(['telescope_uuid' => 'job-entry-uuid']);
    $job->shouldReceive('attempts')->andReturn(1);
    $job->shouldReceive('backoff')->andReturn(null);

    event(new JobProcessing('database', $job));
    event(new JobReleasedAfterException('database', $job));

    $update = collect(Telescope::$updatesQueue)->first(fn ($u) => $u instanceof AttemptUpdate);
    expect($update->changes['lens_attempt_1'])->toHaveKey('outcome', 'released')->not->toHaveKey('backoff_s');
});
