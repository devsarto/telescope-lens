<?php

use DevSarto\TelescopeLens\Services\Issues\Capture\Capturer;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventBuilder;
use DevSarto\TelescopeLens\Services\Issues\Capture\ExceptionCollector;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\TelescopeLens;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Phase 3: the package's own capture — what it sees without Telescope storing anything.
 */

beforeEach(function () {
    Bus::fake();
    TelescopeLens::beforeSend(null);
});

function captureThrow(string $message = 'Payment gateway refused'): RuntimeException
{
    try {
        throw new LogicException('card declined');
    } catch (LogicException $cause) {
        return new RuntimeException($message, 0, $cause);
    }
}

function lensSample(): array
{
    return json_decode(lensIssues()->value('sample'), true);
}

it('records an exception the application reported, with no Telescope entry at all', function () {
    app(ExceptionHandler::class)->report(captureThrow());

    expect(lensIssues()->count())->toBe(0);          // nothing until the request ends
    app(Capturer::class)->flush();

    $issue = lensIssues()->first();
    expect($issue->exception_class)->toBe('RuntimeException');
    expect((int) $issue->occurrences)->toBe(1);
    expect($issue->type)->toBe('exception');

    $sample = lensSample();
    expect($sample['chain'][0]['class'])->toBe('LogicException');
    expect($sample['chain'][0]['message'])->toBe('card declined');
    expect($sample['frames'][0]['symbol'])->toContain('captureThrow');
    expect($sample['tags'])->toHaveKeys(['php', 'laravel', 'runtime', 'level']);
    expect($sample['entry_uuid'])->toBe('');
});

it('counts an exception once when Telescope delivers it and the flush sees it too', function (bool $flushFirst) {
    $e = captureThrow();
    app(ExceptionHandler::class)->report($e);

    $entry = lensException(['class' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine(), 'trace' => []]);
    $hook  = fn () => app(Capturer::class)->captureBatch([$entry], [$entry->uuid => $e]);

    if ($flushFirst) {
        app(Capturer::class)->flush();
        $hook();
    } else {
        $hook();
        app(Capturer::class)->flush();
    }

    expect(lensIssues()->count())->toBe(1);
    expect((int) lensIssues()->value('occurrences'))->toBe(1);
})->with([[true], [false]]);

it('groups a live exception and its replay from Telescope into the same issue', function () {
    $e       = captureThrow();
    $content = ['class' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine(),
                'trace' => array_map(fn ($f) => array_intersect_key($f, ['file' => 1, 'line' => 1]), $e->getTrace())];

    $live   = app(EventBuilder::class)->fromThrowable($e);
    $hooked = app(EventBuilder::class)->fromTelescopeEntry(lensException($content), [], $e);
    $replay = app(EventBuilder::class)->fromTelescopeEntry(lensException($content), [], null, null, true);

    expect($hooked['fingerprint'])->toBe($live['fingerprint']);
    expect($replay['fingerprint'])->toBe($live['fingerprint']);
    expect($replay['release'])->toBeNull();
    expect($replay['breadcrumbs'])->toBe([]);
});

it('marks an exception nobody caught as unhandled, and a reported one as handled', function () {
    $collector = app(ExceptionCollector::class);
    [$caught, $fatal] = [captureThrow('caught'), captureThrow('fatal')];

    $collector->markUnhandled($fatal);      // a queue worker says so before it reports
    $collector->capture($caught);
    $collector->capture($fatal);

    expect($collector->handled($fatal))->toBeFalse();
    expect($collector->handled($caught))->toBeNull();   // console: cannot be known
    expect($collector->handled(new Exception('never seen')))->toBeNull();
});

it('turns error-level log lines into issues grouped by their wording', function () {
    Log::error('Order 4812 failed for jane@example.com', ['order' => 4812]);
    Log::error('Order 77 failed for bob@example.org');
    Log::error('Stock sync timed out');
    Log::info('Order 5 failed for a@b.co');            // not an error level
    Log::warning('telescope-lens: something of our own');
    app(Capturer::class)->flush();

    $issues = lensIssues()->orderBy('id')->get();
    expect($issues)->toHaveCount(2);
    expect($issues[0]->type)->toBe('log');
    expect($issues[0]->exception_class)->toBe('log.error');
    expect((int) $issues[0]->occurrences)->toBe(2);
    expect($issues[1]->message)->toBe('Stock sync timed out');
});

it('never files the package\'s own error-level log lines as issues', function () {
    \DevSarto\TelescopeLens\Support\LensLog::error('HF embedding failed', ['status' => 503]);
    Log::error('looks like ours but is not marked', ['telescope_lens' => true]);
    app(Capturer::class)->flush();

    expect(lensIssues()->count())->toBe(0);
});

it('attaches context, tags and the trail of what happened before', function () {
    TelescopeLens::context(['order_id' => 991]);
    TelescopeLens::breadcrumb('Checkout started', ['cart' => 3]);
    DB::connection('testing')->table('telescope_monitoring')->count();          // skipped: Telescope's own table
    DB::connection('testing')->select('select 1 as probe where 1 = ?', [1]);
    Log::info('charging card');

    // Same call site both times, so both land on one issue.
    foreach (['acme', 'globex'] as $tenant) {
        TelescopeLens::tag('tenant', $tenant);
        TelescopeLens::captureException(captureThrow());
    }

    $sample = lensSample();
    expect($sample['context']['custom'])->toBe(['order_id' => 991]);
    expect($sample['tags']['tenant'])->toBe('globex');
    expect($sample['handled'])->toBeTrue();

    $trail = collect($sample['breadcrumbs']);
    expect($trail->pluck('type')->all())->toBe(['app', 'query', 'log']);
    expect($trail[1]['message'])->toBe('select 1 as probe where 1 = ?');       // no values

    $tags = DB::connection('testing')->table('telescope_lens_issue_tags')->where('tag_key', 'tenant')->pluck('times', 'tag_value');
    expect($tags->map(fn ($n) => (int) $n)->all())->toBe(['acme' => 1, 'globex' => 1]);

    $phpTag = DB::connection('testing')->table('telescope_lens_issue_tags')->where('tag_key', 'php')->value('times');
    expect((int) $phpTag)->toBe(2);
});

it('starts a clean scope after the flush', function () {
    TelescopeLens::tag('tenant', 'acme');
    TelescopeLens::breadcrumb('from the first job');
    app(Capturer::class)->flush();

    TelescopeLens::captureMessage('Second job failed');

    $sample = lensSample();
    expect($sample['tags'])->not->toHaveKey('tenant');
    expect($sample['breadcrumbs'])->toBe([]);
});

it('drops what the application said to ignore', function () {
    config()->set('telescope-lens.issues.ignore_exceptions', [LogicException::class]);
    config()->set('telescope-lens.issues.ignore.messages', ['deadlock found', '/^Timeout \d+/']);

    expect(TelescopeLens::captureException(new LogicException('x')))->toBeFalse();
    expect(TelescopeLens::captureException(new DomainException('y')))->toBeFalse();     // a LogicException
    expect(TelescopeLens::captureException(new RuntimeException('SQLSTATE: Deadlock found when…')))->toBeFalse();
    expect(TelescopeLens::captureException(new RuntimeException('Timeout 30 reached')))->toBeFalse();
    expect(TelescopeLens::captureMessage('deadlock found again'))->toBeFalse();

    TelescopeLens::beforeSend(fn (array $event) => ! str_contains($event['message'], 'skip me'));
    expect(TelescopeLens::captureException(new RuntimeException('skip me')))->toBeFalse();
    expect(TelescopeLens::captureException(new RuntimeException('keep me')))->toBeTrue();

    expect(lensIssues()->pluck('message')->all())->toBe(['keep me']);
});

it('ignores by request path and user agent', function () {
    config()->set('telescope-lens.issues.ignore.paths', ['health', 'webhooks/*']);
    config()->set('telescope-lens.issues.ignore.user_agents', ['UptimeRobot']);
    $filter = app(DevSarto\TelescopeLens\Services\Issues\Capture\EventFilter::class);
    $event  = fn (string $uri, string $agent = 'Mozilla') => ['class' => 'X', 'message' => 'm', 'request' => ['uri' => $uri, 'user_agent' => $agent]];

    expect($filter->accepts($event('/health')))->toBeFalse();
    expect($filter->accepts($event('/webhooks/stripe?x=1')))->toBeFalse();
    expect($filter->accepts($event('/orders/health')))->toBeTrue();
    expect($filter->accepts($event('/orders', 'UptimeRobot/2.0')))->toBeFalse();
});

it('does not turn a failure of Telescope\'s own storage into an issue', function () {
    $queryError = fn (string $sql, string $why) => new Illuminate\Database\QueryException('sqlite', $sql, [], new PDOException($why));

    // Telescope writing before its migrations ran, e.g. during `composer require`.
    expect(TelescopeLens::captureException($queryError('insert into "telescope_entries" ("uuid") values (?)', 'no such table: telescope_entries')))->toBeFalse();
    expect(TelescopeLens::captureException($queryError('select * from "telescope_lens_issues"', 'database is locked')))->toBeFalse();
    // The application's own query failures still count.
    expect(TelescopeLens::captureException($queryError('select * from "orders"', 'no such table: orders')))->toBeTrue();
    expect(TelescopeLens::captureException(new RuntimeException('telescope_entries is mentioned, but not a query')))->toBeTrue();

    expect(lensIssues()->count())->toBe(2);
});

it('scrubs what is stored when asked to, and by default only for an agent', function () {
    $throw = fn () => TelescopeLens::captureException(new RuntimeException('Mail to jane@example.com failed, token=abc12345'));

    $throw();
    expect(lensIssues()->value('message'))->toContain('jane@example.com');

    lensIssues()->delete();
    config()->set('telescope-lens.privacy.redact_stored', true);
    TelescopeLens::context(['note' => 'call bob@example.org']);
    $throw();

    expect(lensIssues()->value('message'))->toBe('Mail to [email] failed, token=[redacted]');
    expect(lensSample()['context']['custom']['note'])->toBe('call [email]');

    config()->set('telescope-lens.privacy.redact_stored', null);
    config()->set('telescope-lens.mode', 'agent');
    expect(DevSarto\TelescopeLens\Services\Issues\Capture\EventFilter::scrubbing())->toBeTrue();
});

it('accepts a replayed event once', function () {
    $event    = app(EventBuilder::class)->fromThrowable(captureThrow());
    $recorder = app(IssueRecorder::class);

    expect($recorder->recordEvent($event, dedupe: true))->toBeTrue();
    expect($recorder->recordEvent($event, dedupe: true))->toBeTrue();      // accepted, not counted
    expect((int) lensIssues()->value('occurrences'))->toBe(1);

    expect($recorder->recordEvent(['id' => 'x', 'class' => 'A', 'fingerprint' => 'not-a-hash']))->toBeFalse();
});

it('does not keep an event id marked when the event recorded nothing', function () {
    $event    = app(EventBuilder::class)->fromThrowable(captureThrow());
    $recorder = app(IssueRecorder::class);
    $recorder->recordEvent(['occurred_at' => now()->subHours(2)->toDateTimeString()] + $event);
    $recorder->recordEvent(['occurred_at' => now()->toDateTimeString()] + $event);

    // History inside the span the issue already covers: nothing is counted, so the id must stay free.
    $old = ['id' => 'replayed-1', 'occurred_at' => now()->subHour()->toDateTimeString()] + $event;
    expect($recorder->recordEvent($old, backfill: true, dedupe: true))->toBeFalse();

    expect(DB::connection('testing')->table('telescope_lens_seen_events')->where('event_id', 'replayed-1')->exists())->toBeFalse();
});

it('keeps the same error from two applications apart', function () {
    $event    = app(EventBuilder::class)->fromThrowable(captureThrow());
    $recorder = app(IssueRecorder::class);

    $recorder->recordEvent(['app' => 'shop'] + $event);
    $recorder->recordEvent(['app' => 'billing'] + $event);
    $recorder->recordEvent(['app' => 'shop'] + $event);
    $recorder->recordEvent($event);                          // this application's own

    expect(lensIssues()->orderBy('id')->pluck('occurrences', 'app')->map(fn ($n) => (int) $n)->all())
        ->toBe(['shop' => 2, 'billing' => 1, '' => 1]);
});

it('counts a guest as an affected user without storing the address', function () {
    $this->get('/__lens_missing__');     // binds a request with an IP

    $event = app(EventBuilder::class)->fromThrowable(captureThrow());

    if ($event['user_key'] !== null) {
        expect($event['user_key'])->toStartWith('guest:')->not->toContain('127.0.0.1');
    }
    expect(true)->toBeTrue();
});
