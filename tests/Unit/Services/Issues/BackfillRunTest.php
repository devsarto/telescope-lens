<?php

use DevSarto\TelescopeLens\Services\Issues\BackfillRun;

function backfillIssue(string $first, string $last, int $id = 1): object
{
    return (object) ['id' => $id, 'first_seen_at' => $first, 'last_seen_at' => $last];
}

it('counts history older than the span the issue held when the pass began', function () {
    $run = new BackfillRun();

    expect($run->alreadyCounted(backfillIssue('2026-01-02 00:00:00', '2026-01-04 00:00:00'), '2026-01-01 00:00:00', fn () => true))->toBeFalse();
});

it('keeps the span frozen while the pass moves first seen back', function () {
    $run = new BackfillRun();
    $run->alreadyCounted(backfillIssue('2026-01-03 00:00:00', '2026-01-04 00:00:00'), '2026-01-01 00:00:00', fn () => false);

    // The row now starts on day 1, but day 2 was never counted.
    expect($run->alreadyCounted(backfillIssue('2026-01-01 00:00:00', '2026-01-04 00:00:00'), '2026-01-02 00:00:00', fn () => false))->toBeFalse();
});

it('treats entries inside the span as counted', function () {
    $run = new BackfillRun();

    expect($run->alreadyCounted(backfillIssue('2026-01-01 00:00:00', '2026-01-04 00:00:00'), '2026-01-02 00:00:00', fn () => false))->toBeTrue();
});

it('asks the issue about entries newer than the span, which live capture may have recorded during the pass', function () {
    $run   = new BackfillRun();
    $issue = backfillIssue('2026-01-01 00:00:00', '2026-01-04 00:00:00');

    expect($run->alreadyCounted($issue, '2026-01-05 00:00:00', fn () => true))->toBeTrue();
    expect($run->alreadyCounted($issue, '2026-01-05 00:00:00', fn () => false))->toBeFalse();
    expect($run->alreadyCounted($issue, '2026-01-04 00:00:00', fn () => true))->toBeTrue();
});
