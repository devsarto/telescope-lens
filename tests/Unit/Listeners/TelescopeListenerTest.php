<?php

use DevSarto\TelescopeLens\Jobs\IndexBatchJob;
use DevSarto\TelescopeLens\Listeners\TelescopeListener;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    Bus::fake();
});

it('dispatches IndexBatchJob once per unique batch_id', function () {
    $listener = new TelescopeListener();

    $entries = [
        (object) ['uuid' => 'uuid-1', 'type' => 'request',   'batch_id' => 'batch-aaa', 'content' => json_encode(['uri' => '/api/orders'])],
        (object) ['uuid' => 'uuid-2', 'type' => 'query',     'batch_id' => 'batch-aaa', 'content' => json_encode([])],
        (object) ['uuid' => 'uuid-3', 'type' => 'exception', 'batch_id' => 'batch-bbb', 'content' => json_encode([])],
    ];

    $listener->handle($entries);

    Bus::assertDispatched(IndexBatchJob::class, fn ($job) => $job->telescopeBatchId === 'batch-aaa' && ! $job->isSynthetic);
    Bus::assertDispatched(IndexBatchJob::class, fn ($job) => $job->telescopeBatchId === 'batch-bbb' && ! $job->isSynthetic);
    Bus::assertDispatchedTimes(IndexBatchJob::class, 2);
});

it('dispatches IndexBatchJob with isSynthetic=true for entries with no batch_id', function () {
    $listener = new TelescopeListener();

    $entries = [
        (object) ['uuid' => 'standalone-uuid', 'type' => 'event', 'batch_id' => null, 'content' => json_encode([])],
    ];

    $listener->handle($entries);

    Bus::assertDispatched(IndexBatchJob::class, fn ($job) => $job->telescopeBatchId === 'standalone-uuid' && $job->isSynthetic === true);
});

it('does not dispatch a second job for the same batch_id seen twice in the same listener call', function () {
    $listener = new TelescopeListener();

    $entries = [
        (object) ['uuid' => 'uuid-a', 'type' => 'request', 'batch_id' => 'batch-dup', 'content' => json_encode(['uri' => '/api/users'])],
        (object) ['uuid' => 'uuid-b', 'type' => 'query',   'batch_id' => 'batch-dup', 'content' => json_encode([])],
        (object) ['uuid' => 'uuid-c', 'type' => 'log',     'batch_id' => 'batch-dup', 'content' => json_encode([])],
    ];

    $listener->handle($entries);

    Bus::assertDispatchedTimes(IndexBatchJob::class, 1);
    Bus::assertDispatched(IndexBatchJob::class, fn ($job) => $job->telescopeBatchId === 'batch-dup');
});

it('filters out telescope-lens own request entries', function () {
    $listener = new TelescopeListener();

    $prefix   = config('telescope-lens.route.prefix', 'telescope-lens');
    $entries  = [
        (object) ['uuid' => 'uuid-x', 'type' => 'request', 'batch_id' => 'batch-lens',
                  'content' => json_encode(['uri' => "/{$prefix}/search"])],
    ];

    $listener->handle($entries);

    Bus::assertNothingDispatched();
});

it('filters out telescope-lens own command entries', function () {
    $listener = new TelescopeListener();

    $entries = [
        (object) ['uuid' => 'uuid-cmd', 'type' => 'command', 'batch_id' => 'batch-cmd',
                  'content' => json_encode(['command' => 'telescope-lens:sync-entries'])],
    ];

    $listener->handle($entries);

    Bus::assertNothingDispatched();
});

it('never throws even when an entry has unexpected shape', function () {
    $listener = new TelescopeListener();

    // Malformed entry: missing properties
    $entries = [(object) ['uuid' => 'bad-uuid']];

    expect(fn () => $listener->handle($entries))->not->toThrow(Throwable::class);
});

it('dispatches nothing when given an empty entries array', function () {
    $listener = new TelescopeListener();

    $listener->handle([]);

    Bus::assertNothingDispatched();
});
