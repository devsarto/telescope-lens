<?php

use DevSarto\TelescopeLens\Jobs\IndexBatchJob;
use DevSarto\TelescopeLens\Jobs\SendIssueAlertJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\IncomingExceptionEntry;
use Laravel\Telescope\Telescope;

/**
 * Drives the hook this package registers with Telescope::afterStoring() using
 * Telescope's own entry objects, exactly as Telescope::store() does.
 */
function runAfterStoringHook(array $entries, string $batchId): mixed
{
    foreach ($entries as $entry) {
        $entry->batchId($batchId);
    }

    // Exactly how Telescope::store() invokes its hooks.
    return collect(Telescope::$afterStoringHooks)->every->__invoke($entries, $batchId);
}

function thrownAt(): RuntimeException
{
    return new RuntimeException('Inventory service unreachable');
}

beforeEach(fn () => Bus::fake());

it('turns a real Telescope exception entry into an issue', function () {
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/abc');

    $exception = thrownAt();
    $batchId   = (string) Str::orderedUuid();

    $request = IncomingEntry::make([
        'method' => 'GET', 'uri' => '/inventory/7', 'response_status' => 500,
        'user' => ['id' => 9, 'name' => 'Sam', 'email' => 'sam@example.com'],
    ])->type('request');

    $entry = IncomingExceptionEntry::make($exception, [
        'class'   => get_class($exception),
        'file'    => $exception->getFile(),
        'line'    => $exception->getLine(),
        'message' => $exception->getMessage(),
        'trace'   => collect($exception->getTrace())->map(fn ($f) => array_intersect_key($f, ['file' => 1, 'line' => 1]))->all(),
    ])->type('exception');

    $result = runAfterStoringHook([$request, $entry], $batchId);

    // A falsy return would stop hooks registered after ours (Telescope uses `every`).
    expect($result)->toBeTrue();

    $issue = lensIssues()->first();
    expect($issue)->not->toBeNull();
    expect($issue->exception_class)->toBe('RuntimeException');
    expect($issue->message)->toBe('Inventory service unreachable');
    expect($issue->culprit)->toBe('GET /inventory/7');
    expect($issue->last_batch_id)->toBe($batchId);
    expect($issue->last_entry_uuid)->toBe($entry->uuid);
    expect((int) $issue->users_affected)->toBe(1);
    // This file is real and readable, so the fingerprint resolved the enclosing function.
    expect(json_decode($issue->sample, true)['frames'][0]['symbol'])->toEndWith('@thrownAt');

    Bus::assertDispatched(SendIssueAlertJob::class, fn ($job) => $job->issueId === (int) $issue->id && $job->reason === 'new');
    // The existing indexing pipeline still runs for the same batch.
    Bus::assertDispatched(IndexBatchJob::class, fn ($job) => $job->telescopeBatchId === $batchId);
});

it('groups two throws from the same place into one issue', function () {
    foreach ([1, 2] as $i) {
        $exception = thrownAt();
        $entry = IncomingExceptionEntry::make($exception, [
            'class' => get_class($exception), 'file' => $exception->getFile(), 'line' => $exception->getLine(),
            'message' => $exception->getMessage(), 'trace' => [],
        ])->type('exception');

        runAfterStoringHook([$entry], (string) Str::orderedUuid());
    }

    expect(lensIssues()->count())->toBe(1);
    expect((int) lensIssues()->value('occurrences'))->toBe(2);
});

it('passes the exception family hash that Telescope computes in a method', function () {
    $captured = null;
    app()->instance(\DevSarto\TelescopeLens\Listeners\TelescopeListener::class, new class($captured) extends \DevSarto\TelescopeLens\Listeners\TelescopeListener {
        public function __construct(public mixed &$captured) {}

        public function handle(array $entries): void
        {
            $this->captured = $entries;
        }
    });

    $exception = thrownAt();
    $entry = IncomingExceptionEntry::make($exception, [
        'class' => get_class($exception), 'file' => $exception->getFile(), 'line' => $exception->getLine(),
        'message' => $exception->getMessage(), 'trace' => [],
    ])->type('exception');

    runAfterStoringHook([$entry], (string) Str::orderedUuid());

    expect($captured[0]->family_hash)->toBe(md5($exception->getFile() . $exception->getLine()));
});

it('does not let a broken recorder stop Telescope or the other hooks', function () {
    app()->bind(\DevSarto\TelescopeLens\Services\Issues\IssueRecorder::class, fn () => throw new RuntimeException('container is on fire'));

    $entry = IncomingEntry::make(['method' => 'GET', 'uri' => '/ok'])->type('request');

    expect(runAfterStoringHook([$entry], (string) Str::orderedUuid()))->toBeTrue();
});

it('runs even though Telescope\'s ModelWatcher registers a hook that returns nothing', function () {
    // Reproduce a real application: ModelWatcher's hook is registered first (it returns
    // null), then this package boots. Collection::every() stops at the first falsy
    // return, so a hook appended after ModelWatcher's would never be called.
    $modelWatcherRan = false;
    Telescope::$afterStoringHooks = [];
    Telescope::afterStoring(function () use (&$modelWatcherRan) {
        $modelWatcherRan = true;
    });

    $provider = new \DevSarto\TelescopeLens\TelescopeLensServiceProvider(app());
    (new ReflectionMethod($provider, 'registerTelescopeListener'))->invoke($provider);

    $exception = thrownAt();
    $entry = IncomingExceptionEntry::make($exception, [
        'class' => get_class($exception), 'file' => $exception->getFile(), 'line' => $exception->getLine(),
        'message' => $exception->getMessage(), 'trace' => [],
    ])->type('exception');

    runAfterStoringHook([$entry], (string) Str::orderedUuid());

    expect(lensIssues()->count())->toBe(1);
    expect($modelWatcherRan)->toBeTrue();   // and the rest of the chain still runs
});

it('reads request context from entries Telescope has already JSON-encoded', function () {
    // Telescope's DatabaseEntriesRepository::store() overwrites $entry->content with a JSON
    // string for every non-exception entry before the afterStoring hooks are called.
    $batchId   = (string) Str::orderedUuid();
    $exception = thrownAt();

    $request = \Laravel\Telescope\IncomingEntry::make([
        'method' => 'POST', 'uri' => '/checkout', 'response_status' => 500, 'controller_action' => 'CheckoutController@store',
    ])->type('request')->batchId($batchId);
    $request->content = json_encode($request->content);

    $entry = IncomingExceptionEntry::make($exception, [
        'class' => get_class($exception), 'file' => $exception->getFile(), 'line' => $exception->getLine(),
        'message' => $exception->getMessage(), 'trace' => [],
    ])->type('exception')->batchId($batchId);

    runAfterStoringHook([$request, $entry], $batchId);

    expect(lensIssues()->count())->toBe(1);
    $issue = lensIssues()->first();
    expect($issue->culprit)->toBe('POST /checkout');
    expect(json_decode($issue->sample, true)['request'])->toMatchArray(['status' => 500, 'action' => 'CheckoutController@store']);
});
