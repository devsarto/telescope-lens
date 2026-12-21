<?php

require_once __DIR__ . '/../Queue/WorkerHarness.php';

use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use DevSarto\TelescopeLens\Services\Issues\Capture\CaptureRegistrar;
use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use DevSarto\TelescopeLens\Services\Performance\WorkRollup;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ChildJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FailingJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/*
 * The Overview, Releases, Outbound HTTP, Queries and Alerts pages: what each records, and
 * what each page reads back.
 */

beforeEach(function () {
    bootRealQueue($this->app);
    config(['telescope-lens.performance.enabled' => true, 'telescope-lens.performance.slow_request_ms' => 0]);
    // The listeners register at boot when performance is on; here it is turned on after boot.
    (fn () => $this->performance())->call(new CaptureRegistrar($this->app));
});

afterEach(fn () => tearDownRealQueue());

function pagesQueue(Closure $dispatch): void
{
    Laravel\Telescope\Telescope::startRecording(false);
    $dispatch();
    Laravel\Telescope\Telescope::store(app(Laravel\Telescope\Contracts\EntriesRepository::class));
}

it('rolls outgoing HTTP calls up per host, a 5xx or no answer counting as failed', function () {
    Http::fake([
        'api.stripe.test/*'   => Http::sequence()->push('ok', 200)->push('busy', 503)->push('missing', 404),
        'carrier.test:8443/*' => Http::failedConnection('refused'),
    ]);
    Route::get('/checkout', function () {
        foreach (range(1, 3) as $i) {
            Http::get('https://api.stripe.test/charges');
        }
        try {
            Http::get('https://carrier.test:8443/rates');
        } catch (ConnectionException) {
        }

        return 'ok';
    });

    $this->get('/checkout')->assertOk();
    app()->terminate();

    $hosts = collect($this->getJson('/telescope-lens/http')->assertOk()->json('hosts'))->keyBy('host');
    expect($hosts['api.stripe.test'])->toMatchArray(['calls' => 3, 'failed' => 1, 'server_errors' => 1, 'client_errors' => 1, 'connection_errors' => 0])
        ->and($hosts['carrier.test:8443'])->toMatchArray(['calls' => 1, 'failed' => 1, 'connection_errors' => 1, 'p95' => null])
        ->and($hosts['carrier.test:8443']['last_failed_at'])->not->toBeNull()
        ->and(array_key_first($hosts->all()))->toBe('carrier.test:8443');   // the failing first
});

it('rolls query patterns up with their executions per run, call site and Telescope family hash', function () {
    Route::get('/orders', function () {
        foreach (range(1, 12) as $id) {
            DB::connection('testing')->select('select * from telescope_monitoring where id = ?', [$id]);
            DB::connection('testing')->select('select ? as n', [$id]);
        }

        return 'ok';
    });

    $this->get('/orders')->assertOk();
    $this->get('/orders')->assertOk();
    app()->terminate();

    $patterns = collect($this->getJson('/telescope-lens/queries')->assertOk()->json('queries'))->keyBy('sql');
    $repeated = $patterns['select ? as n'];

    expect($repeated)->toMatchArray(['executions' => 24, 'runs' => 2, 'per_run' => 12.0, 'n_plus_one' => 2, 'family_hash' => md5('select ? as n')])
        // This file, whatever the folder the package is checked out in is called.
        ->and($repeated['location'])->toMatch('#(^|/)tests/Feature/Pages/PagesTest\.php:\d+$#')
        // Telescope's own tables are its work, not the application's.
        ->and($patterns->keys()->filter(fn ($sql) => str_contains($sql, 'telescope_')))->toBeEmpty();

    // The pattern opens its statements in Explore, by Telescope's indexed family hash column.
    $statements = collect($this->getJson('/telescope-lens/entries?type=query&family_hash=' . $repeated['family_hash'])->assertOk()->json('entries') ?? []);
    expect(storedEntries('query')->where('family_hash', md5('select ? as n')))->toHaveCount(24)
        ->and($statements)->not->toBeEmpty()
        ->and($statements->pluck('family_hash')->unique()->all())->toBe([md5('select ? as n')]);
});

it('tags each outgoing call with its host, so a host opens its calls', function () {
    Http::fake(['api.stripe.test/*' => Http::response('ok')]);
    Route::get('/pay', fn () => Http::get('https://api.stripe.test/charges')->body());

    $this->get('/pay')->assertOk();

    $call = storedEntries('client_request')->sole();
    expect(tagsOf($call->uuid))->toContain('host:api.stripe.test');
});

it('writes at most the costliest patterns of a run, whatever it did', function () {
    $recorder = app(PerformanceRecorder::class);
    foreach (range(1, WorkRollup::MAX_ROWS + 5) as $i) {
        $recorder->query("select * from t{$i}", $i);
    }
    $recorder->responded(200, 'GET', '/many', microtime(true));
    $recorder->flush();

    $sql = collect($this->getJson('/telescope-lens/queries')->json('queries'))->pluck('sql');
    expect($sql)->toHaveCount(WorkRollup::MAX_ROWS)->and($sql->first())->toBe('select * from t' . (WorkRollup::MAX_ROWS + 5));
});

it('records a queued job\'s queries when its attempt ends', function () {
    pagesQueue(fn () => ChildJob::dispatch()->onConnection('database'));
    workUntilEmpty();

    // The value written into the SQL is not kept: the pattern is.
    expect(collect($this->getJson('/telescope-lens/queries')->json('queries'))->pluck('sql')->all())->toBe(['select ?']);
});

it('keeps a history of every alert sent, and why a delivery failed', function () {
    config(['telescope-lens.alerts.channels' => [
        'ops'   => ['type' => 'slack', 'webhook_url' => 'https://hooks.slack.test/ok'],
        'pager' => ['type' => 'webhook', 'url' => 'https://pager.test/hook'],
    ]]);
    Http::fake(['hooks.slack.test/*' => Http::response('ok'), 'pager.test/*' => Http::response('down', 500)]);
    $issue = lensIssue(['exception_class' => 'App\\Exceptions\\PaymentFailed', 'message' => 'Card was declined']);

    app(AlertSender::class)->send($issue, 'new');
    app(AlertSender::class)->notice(['event' => 'app.silent', 'headline' => 'billing went silent', 'text' => 'No events for 2 hours']);

    $page = $this->getJson('/telescope-lens/alerts')->assertOk();
    $sent = collect($page->json('sent'));

    expect($sent)->toHaveCount(4)
        ->and($sent->where('issue_id', (int) $issue->id)->pluck('delivered', 'channel')->all())->toBe(['pager' => false, 'ops' => true])
        ->and($sent->firstWhere('channel', 'pager')['error'])->not->toBeEmpty()
        ->and($sent->firstWhere('issue_id', (int) $issue->id)['headline'])->toContain('PaymentFailed: Card was declined')
        ->and($sent->whereNull('issue_id')->pluck('headline')->unique()->all())->toBe(['billing went silent'])
        ->and($page->json('summary'))->toBe(['sent' => 4, 'failed' => 2])
        ->and($this->getJson('/telescope-lens/alerts?delivered=0')->json('sent'))->toHaveCount(2);
});

it('leaves Lens\'s own alert deliveries out of the application\'s outgoing calls', function () {
    config(['telescope-lens.alerts.channels' => ['ops' => ['type' => 'slack', 'webhook_url' => 'https://hooks.slack.test/ok']]]);
    Http::fake(['hooks.slack.test/*' => Http::response('ok'), 'api.stripe.test/*' => Http::response('ok')]);
    $issue = lensIssue(['message' => 'Card was declined']);
    Route::get('/pay', function () use ($issue) {
        Http::get('https://api.stripe.test/charges');
        app(AlertSender::class)->send($issue, 'new');

        return 'ok';
    });

    $this->get('/pay')->assertOk();
    app()->terminate();

    expect(collect($this->getJson('/telescope-lens/http')->json('hosts'))->pluck('host')->all())->toBe(['api.stripe.test']);
});

it('never puts a percentile past the slowest time measured', function () {
    $recorder = app(PerformanceRecorder::class);
    foreach (range(1, 20) as $i) {
        $recorder->query('select ? as quick', 0.4);
    }
    $recorder->http('api.stripe.test', 200, 3.0);
    $recorder->responded(200, 'GET', '/quick', microtime(true));
    $recorder->flush();

    $query = collect($this->getJson('/telescope-lens/queries')->json('queries'))->firstWhere('sql', 'select ? as quick');
    $host  = collect($this->getJson('/telescope-lens/http')->json('hosts'))->firstWhere('host', 'api.stripe.test');
    expect($query['p95'])->toBeLessThanOrEqual($query['max_ms'])
        ->and($host['p95'])->toBeLessThanOrEqual($host['max_ms'])
        ->and($host['p95'])->toBeLessThanOrEqual(3);
});

it('lists on Overview only what needs attention, each with what it opens', function () {
    expect($this->getJson('/telescope-lens/overview')->assertOk()->json('attention'))->toBe([]);

    lensIssue(['message' => 'Card was declined']);
    lensIssue(['message' => 'Back again', 'first_seen_at' => now()->subDays(3)->toDateTimeString(), 'regressed_at' => now()->subHour()->toDateTimeString()]);
    lensIssue(['message' => 'Old and quiet', 'first_seen_at' => now()->subDays(3)->toDateTimeString()]);
    pagesQueue(fn () => FailingJob::dispatch()->onConnection('database'));
    workUntilEmpty();

    $attention = $this->getJson('/telescope-lens/overview')->json('attention');

    expect(array_keys($attention))->toContain('new_issues', 'regressed_issues', 'failing_jobs')
        ->and($attention['failing_jobs']['rows'][0])->toMatchArray(['name' => FailingJob::class, 'failed' => 1])
        // The job's failure is an issue of its own, new too; the old quiet one is not listed.
        ->and(collect($attention['new_issues']['rows'])->pluck('message')->sort()->values()->all())->toBe(['Card processor unreachable', 'Card was declined'])
        ->and(collect($attention['regressed_issues']['rows'])->pluck('message')->all())->toBe(['Back again']);
});

it('shows on Releases the issues a release brought and those that came back in it', function () {
    lensIssue(['message' => 'Born in 2.0', 'first_release' => '2.0', 'last_release' => '2.0']);
    lensIssue(['message' => 'From 1.9, back in 2.0', 'first_release' => '1.9', 'last_release' => '2.0', 'regressed_at' => now()->toDateTimeString(), 'regressed_in_release' => '2.0']);
    // Came back in 1.9 and is still seen in 2.0: it stays under the release it came back in.
    lensIssue(['message' => 'Back in 1.9, seen in 2.0', 'first_release' => '1.8', 'last_release' => '2.0', 'regressed_at' => now()->subDay()->toDateTimeString(), 'regressed_in_release' => '1.9']);
    lensIssue(['message' => 'Only 1.9', 'first_release' => '1.9', 'last_release' => '1.9']);

    $page = $this->getJson('/telescope-lens/releases/issues?' . http_build_query(['version' => '2.0', 'app' => '', 'environment' => 'testing']))->assertOk();

    expect(collect($page->json('new'))->pluck('message')->all())->toBe(['Born in 2.0'])
        ->and(collect($page->json('regressed'))->pluck('message')->all())->toBe(['From 1.9, back in 2.0']);
    $this->getJson('/telescope-lens/releases/issues')->assertStatus(422);
});
