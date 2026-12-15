<?php

use DevSarto\TelescopeLens\Events\IssueAlertRaised;
use DevSarto\TelescopeLens\Jobs\SendIssueAlertJob;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Bus::fake();
    config()->set('telescope-lens.release', 'v1.4.0');
});

function recorder(): IssueRecorder
{
    return app(IssueRecorder::class);
}

it('does nothing for a batch without exceptions', function () {
    $recorded = recorder()->record([lensEntry('request', ['uri' => '/ok', 'method' => 'GET'])]);

    expect($recorded)->toBe(0);
    expect(lensIssues()->count())->toBe(0);
});

it('creates an issue with a self-contained snapshot on the first occurrence', function () {
    $batch = 'batch-1';
    $request = lensEntry('request', [
        'method' => 'POST', 'uri' => '/checkout', 'response_status' => 500,
        'controller_action' => 'App\\Http\\Controllers\\CheckoutController@store',
        'user' => ['id' => 42, 'name' => 'Ada', 'email' => 'ada@example.com'],
        'hostname' => 'web-1',
    ], $batch);
    $exception = lensException(['line_preview' => [144 => '$x = 1;', 145 => 'throw new RuntimeException();']], $batch);

    expect(recorder()->record([$request, $exception]))->toBe(1);

    $issue = lensIssues()->first();
    expect($issue->status)->toBe('unresolved');
    expect($issue->exception_class)->toBe('RuntimeException');
    expect($issue->message)->toBe('Payment gateway timeout');
    expect($issue->file)->toBe('app/Services/PaymentService.php');
    expect((int) $issue->line)->toBe(145);
    expect($issue->culprit)->toBe('POST /checkout');
    expect((int) $issue->occurrences)->toBe(1);
    expect((int) $issue->users_affected)->toBe(1);
    expect($issue->first_release)->toBe('v1.4.0');
    expect($issue->environment)->toBe('testing');
    expect($issue->last_batch_id)->toBe($batch);

    $sample = json_decode($issue->sample, true);
    expect($sample['frames'])->toHaveCount(3);
    expect($sample['frames'][2]['in_app'])->toBeFalse();
    expect($sample['request']['uri'])->toBe('/checkout');
    expect($sample['line_preview'])->toHaveKey('145');
    expect($sample['user_id'])->toBe('42');
    expect($sample['hostname'])->toBe('web-1');
    // Identity is reduced to the id — the snapshot outlives Telescope's own retention.
    expect($issue->sample)->not->toContain('ada@example.com');

    expect(DB::connection('testing')->table('telescope_lens_issue_events')->count())->toBe(1);
    expect((int) DB::connection('testing')->table('telescope_lens_issue_stats')->value('count'))->toBe(1);
});

it('counts repeat occurrences on the same issue and tracks distinct users', function () {
    $user = fn (int $id) => ['user' => ['id' => $id]];

    recorder()->record([lensException($user(1))]);
    recorder()->record([lensException($user(1) + ['message' => 'Payment gateway timeout (retry 2)'])]);
    recorder()->record([lensException($user(2))]);
    recorder()->record([lensException()]);

    expect(lensIssues()->count())->toBe(1);

    $issue = lensIssues()->first();
    expect((int) $issue->occurrences)->toBe(4);
    expect((int) $issue->users_affected)->toBe(2);
    expect((int) DB::connection('testing')->table('telescope_lens_issue_stats')->sum('count'))->toBe(4);
});

it('keeps different exceptions apart', function () {
    recorder()->record([lensException()]);
    recorder()->record([lensException(['class' => 'LogicException'])]);
    recorder()->record([lensException(['file' => 'app/Jobs/SyncInventory.php', 'trace' => []])]);

    expect(lensIssues()->count())->toBe(3);
});

it('skips ignored exception classes, including subclasses', function () {
    config()->set('telescope-lens.issues.ignore_exceptions', [\LogicException::class]);

    recorder()->record([lensException(['class' => 'InvalidArgumentException'])]);   // extends LogicException
    recorder()->record([lensException(['class' => 'LogicException'])]);
    recorder()->record([lensException(['class' => 'RuntimeException'])]);

    expect(lensIssues()->pluck('exception_class')->all())->toBe(['RuntimeException']);
});

it('records nothing when issue tracking is disabled', function () {
    config()->set('telescope-lens.issues.enabled', false);

    expect(recorder()->record([lensException()]))->toBe(0);
    expect(lensIssues()->count())->toBe(0);
});

it('reopens a resolved issue as a regression', function () {
    recorder()->record([lensException()]);
    lensIssues()->update(['status' => 'resolved', 'resolved_at' => now()->toDateTimeString()]);

    recorder()->record([lensException()]);

    $issue = lensIssues()->first();
    expect($issue->status)->toBe('unresolved');
    expect((int) $issue->regressions)->toBe(1);
    expect($issue->regressed_at)->not->toBeNull();
    expect((int) $issue->occurrences)->toBe(2);
});

it('keeps counting an ignored issue without reopening it', function () {
    recorder()->record([lensException()]);
    lensIssues()->update(['status' => 'ignored']);

    recorder()->record([lensException()]);

    $issue = lensIssues()->first();
    expect($issue->status)->toBe('ignored');
    expect((int) $issue->occurrences)->toBe(2);
    expect((int) $issue->regressions)->toBe(0);
});

it('caps the stored occurrences per issue', function () {
    config()->set('telescope-lens.issues.max_events_per_issue', 5);

    foreach (range(1, 12) as $i) {
        recorder()->record([lensException()]);
    }
    $issue = lensIssues()->first();
    recorder()->trimEvents((int) $issue->id);

    $events = DB::connection('testing')->table('telescope_lens_issue_events');
    expect($events->count())->toBe(5);
    expect((int) $issue->occurrences)->toBe(12);   // the counter is not capped
});

it('never throws when the issue tables are missing', function () {
    Schema::connection('testing')->drop('telescope_lens_issues');

    expect(recorder()->record([lensException()]))->toBe(0);
});

it('survives malformed exception content', function () {
    $broken = (object) ['uuid' => 'x', 'type' => 'exception', 'content' => '{not json', 'batch_id' => null];

    expect(recorder()->record([$broken]))->toBe(0);
    expect(lensIssues()->count())->toBe(0);
});

it('is idempotent when replaying stored entries', function () {
    $old = lensException([], null, '2026-01-01 10:00:00');
    $new = lensException([], null, '2026-01-01 11:00:00');

    recorder()->record([$old], alert: false, backfill: true);
    recorder()->record([$new], alert: false, backfill: true);
    // Second run over the same history.
    recorder()->record([$old], alert: false, backfill: true);
    recorder()->record([$new], alert: false, backfill: true);

    $issue = lensIssues()->first();
    expect((int) $issue->occurrences)->toBe(2);
    expect($issue->first_seen_at)->toBe('2026-01-01 10:00:00');
    expect($issue->last_seen_at)->toBe('2026-01-01 11:00:00');
});

// ─── Alerts ──────────────────────────────────────────────────────────────────

it('queues exactly one alert for a new issue when a channel is configured', function () {
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/abc');

    recorder()->record([lensException()]);
    recorder()->record([lensException()]);
    recorder()->record([lensException()]);

    Bus::assertDispatchedTimes(SendIssueAlertJob::class, 1);
    Bus::assertDispatched(SendIssueAlertJob::class, fn ($job) => $job->reason === 'new');
});

it('fires the event but queues nothing when no channel is configured', function () {
    Event::fake([IssueAlertRaised::class]);

    recorder()->record([lensException()]);

    Event::assertDispatched(IssueAlertRaised::class, fn ($e) => $e->reason === 'new');
    Bus::assertNotDispatched(SendIssueAlertJob::class);
});

it('alerts on a regression', function () {
    config()->set('telescope-lens.alerts.mail.to', ['oncall@example.com']);

    recorder()->record([lensException()]);
    lensIssues()->update(['status' => 'resolved']);
    recorder()->record([lensException()]);
    recorder()->record([lensException()]);

    Bus::assertDispatchedTimes(SendIssueAlertJob::class, 2);
    Bus::assertDispatched(SendIssueAlertJob::class, fn ($job) => $job->reason === 'regression');
});

it('alerts once when an issue spikes, then respects the cooldown', function () {
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/abc');
    config()->set('telescope-lens.alerts.spike.threshold', 5);
    config()->set('telescope-lens.alerts.throttle_minutes', 30);

    recorder()->record([lensException()]);
    // The "new" alert happened a while ago.
    lensIssues()->update(['last_alerted_at' => now()->subHours(2)->toDateTimeString()]);

    foreach (range(2, 9) as $i) {
        recorder()->record([lensException()]);
    }

    Bus::assertDispatchedTimes(SendIssueAlertJob::class, 2);
    Bus::assertDispatched(SendIssueAlertJob::class, fn ($job) => $job->reason === 'spike');
});

it('stays silent for ignored issues and when alerts are disabled', function () {
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/abc');
    config()->set('telescope-lens.alerts.spike.threshold', 2);
    config()->set('telescope-lens.alerts.enabled', false);

    recorder()->record([lensException()]);
    Bus::assertNotDispatched(SendIssueAlertJob::class);

    config()->set('telescope-lens.alerts.enabled', true);
    lensIssues()->update(['status' => 'ignored']);
    foreach (range(1, 5) as $i) {
        recorder()->record([lensException()]);
    }

    Bus::assertNotDispatched(SendIssueAlertJob::class);
});

it('stops alerting once the hourly cap is reached', function () {
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/abc');
    config()->set('telescope-lens.alerts.max_per_hour', 3);

    foreach (range(1, 8) as $i) {
        recorder()->record([lensException(['class' => "App\\Exceptions\\Broken{$i}"])]);
    }

    expect(lensIssues()->count())->toBe(8);
    Bus::assertDispatchedTimes(SendIssueAlertJob::class, 3);
});

it('does not alert while replaying history', function () {
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/abc');

    recorder()->record([lensException()], alert: false, backfill: true);

    Bus::assertNotDispatched(SendIssueAlertJob::class);
});

it('points the issue at application code when the exception is thrown inside the framework', function () {
    $recorder = app(DevSarto\TelescopeLens\Services\Issues\IssueRecorder::class);

    $recorder->record([lensException([
        'class'   => 'Illuminate\\Database\\QueryException',
        'message' => 'SQLSTATE[42S02]: no such table: permits',
        'file'    => base_path('vendor/laravel/framework/src/Illuminate/Database/Connection.php'),
        'line'    => 857,
        'trace'   => [
            ['file' => base_path('vendor/laravel/framework/src/Illuminate/Database/Connection.php'), 'line' => 812],
            ['file' => base_path('app/Services/PermitService.php'), 'line' => 44],
            ['file' => base_path('app/Http/Controllers/PermitController.php'), 'line' => 21],
        ],
    ])], alert: false);

    $issue = lensIssues()->first();
    expect($issue->file)->toBe('app/Services/PermitService.php');
    expect((int) $issue->line)->toBe(44);

    // The real throw site is still the first frame of the snapshot.
    $frames = json_decode($issue->sample, true)['frames'];
    expect($frames[0]['file'])->toContain('vendor/laravel/framework');
    expect($frames[0]['in_app'])->toBeFalse();
});
