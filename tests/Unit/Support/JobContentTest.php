<?php

use DevSarto\TelescopeLens\Support\JobContent;

it('reads the job name Telescope records, falling back to older keys', function () {
    expect(JobContent::name(['name' => 'App\\Jobs\\A', 'displayName' => 'Other']))->toBe('App\\Jobs\\A')
        ->and(JobContent::name(['displayName' => 'App\\Jobs\\B']))->toBe('App\\Jobs\\B')
        ->and(JobContent::name(['job' => 'App\\Jobs\\C']))->toBe('App\\Jobs\\C')
        ->and(JobContent::name(['name' => '']))->toBeNull();
});

it('reads the failure message from the array Telescope stores, or an older string', function () {
    expect(JobContent::failureMessage(['exception' => ['message' => 'Gateway timeout', 'trace' => []]]))->toBe('Gateway timeout')
        ->and(JobContent::failureMessage(['exception' => 'Connection refused']))->toBe('Connection refused')
        ->and(JobContent::failureMessage(['exception' => ['trace' => []]]))->toBeNull()
        ->and(JobContent::failureMessage([]))->toBeNull();
});

it('keeps each attempt under its own key up to the cap, and after it only the latest', function () {
    $past = JobContent::MAX_ATTEMPTS + 1;

    expect(JobContent::attemptChange(1, ['outcome' => 'processed']))
        ->toBe(['lens_attempt_1' => ['attempt' => 1, 'outcome' => 'processed']])
        ->and(JobContent::attemptChange($past, ['outcome' => 'released']))->toBe(['lens_attempt_last' => ['attempt' => $past, 'outcome' => 'released']])
        ->and(JobContent::attemptChange($past + 1, ['outcome' => 'failed']))->toBe(['lens_attempt_last' => ['attempt' => $past + 1, 'outcome' => 'failed']])
        ->and(JobContent::attemptChange(0, ['outcome' => 'released']))->toBe([]);
});

it('lists the latest attempt past the cap after the ones kept, and knows the job\'s latest attempt', function () {
    $content = [
        'lens_attempt_1'    => ['attempt' => 1, 'outcome' => 'released'],
        'lens_attempt_last' => ['attempt' => 14, 'outcome' => 'failed'],
    ];

    expect(array_column(JobContent::attempts($content), 'outcome', 'attempt'))->toBe([1 => 'released', 14 => 'failed'])
        ->and(JobContent::lastAttempt($content))->toBe(14)
        ->and(JobContent::lastAttempt(['attempt' => 3]))->toBe(3)
        ->and(JobContent::lastAttempt([]))->toBe(0);
});

it('reads a queue\'s name from the URL an SQS worker is handed', function (string $given, string $name) {
    expect(JobContent::queueName($given))->toBe($name);
})->with([
    'a name'            => ['orders', 'orders'],
    'an SQS URL'        => ['https://sqs.eu-west-1.amazonaws.com/123456789012/orders', 'orders'],
    'a FIFO queue'      => ['https://sqs.eu-west-1.amazonaws.com/123456789012/orders.fifo', 'orders.fifo'],
    'a trailing slash'  => ['https://sqs.eu-west-1.amazonaws.com/123456789012/orders/', 'orders'],
    'none'              => ['', ''],
]);

it('lists attempts in order and works out the wait after a release from its backoff', function () {
    $content = [
        'lens_attempt_2' => ['attempt' => 2, 'outcome' => 'processed', 'started_at' => '2026-12-20T10:00:42.500000+00:00', 'duration_ms' => 5.0],
        'lens_attempt_1' => ['attempt' => 1, 'outcome' => 'released', 'started_at' => '2026-12-20T10:00:10.000000+00:00', 'duration_ms' => 500.0, 'backoff_s' => 30, 'wait_ms' => 120.0],
        'lens_attempt_x' => 'not an attempt',
    ];

    $attempts = JobContent::attempts($content);

    // Released at 10:00:10.5, due again at 10:00:40.5, picked up at 10:00:42.5.
    expect(array_column($attempts, 'attempt'))->toBe([1, 2])
        ->and($attempts[0]['wait_ms'])->toBe(120.0)
        ->and($attempts[1]['wait_ms'])->toBe(2000.0)
        ->and(JobContent::queueWaitMs($content))->toBe(2000.0);
});

it('does not guess a wait it cannot know', function () {
    $content = [
        // Released by the job itself: the backoff is not known.
        'lens_attempt_1' => ['attempt' => 1, 'outcome' => 'released', 'started_at' => '2026-12-20T10:00:10.000000+00:00', 'duration_ms' => 5.0],
        'lens_attempt_2' => ['attempt' => 2, 'outcome' => 'processed', 'started_at' => '2026-12-20T10:01:00.000000+00:00', 'duration_ms' => 5.0],
        // Attempt 3 never recorded (a timeout): attempt 4 has nothing to measure from.
        'lens_attempt_4' => ['attempt' => 4, 'outcome' => 'failed', 'started_at' => '2026-12-20T10:05:00.000000+00:00', 'duration_ms' => 5.0],
    ];

    expect(array_column(JobContent::attempts($content), 'wait_ms'))->toBe([null, null, null])
        ->and(JobContent::queueWaitMs($content))->toBeNull()
        ->and(JobContent::queueWaitMs([]))->toBeNull();
});
