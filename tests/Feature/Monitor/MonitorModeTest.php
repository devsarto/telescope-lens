<?php

use DevSarto\TelescopeLens\Jobs\SendAlertNoticeJob;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventBuilder;
use DevSarto\TelescopeLens\Services\Issues\Capture\Scope;
use DevSarto\TelescopeLens\Services\Issues\Capture\ShutdownCapture;
use DevSarto\TelescopeLens\Services\Monitor\AppMonitor;
use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use DevSarto\TelescopeLens\Services\ReleaseResolver;
use DevSarto\TelescopeLens\Services\Transport\EventTransport;
use DevSarto\TelescopeLens\Services\Transport\HttpTransport;
use DevSarto\TelescopeLens\Services\Transport\LocalTransport;
use DevSarto\TelescopeLens\Services\Transport\Spool;
use DevSarto\TelescopeLens\Services\Transport\SpoolFlusher;
use DevSarto\TelescopeLens\TelescopeLens;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4: the spool, fatal errors, and the agent / monitor pair.
 */

const LENS_TOKEN = 'shop-token-0123456789';

beforeEach(function () {
    Bus::fake();
    $this->spoolDir = sys_get_temp_dir() . '/lens-spool-' . bin2hex(random_bytes(4));
    config()->set('telescope-lens.spool.path', $this->spoolDir);
    app()->forgetInstance(Spool::class);
    app()->forgetInstance(SpoolFlusher::class);
    app()->forgetInstance(LocalTransport::class);
    app()->forgetInstance(HttpTransport::class);
    app()->forgetInstance(EventTransport::class);
});

afterEach(function () {
    array_map('unlink', glob($this->spoolDir . '/{,.}*.{json,tmp}', GLOB_BRACE) ?: []);
    foreach (['forward', 'held'] as $sub) {
        array_map('unlink', glob($this->spoolDir . "/{$sub}/*.json") ?: []);
        @rmdir($this->spoolDir . "/{$sub}");
    }
    @rmdir($this->spoolDir);
});

function lensEvent(string $message = 'Gateway down'): array
{
    return app(EventBuilder::class)->fromThrowable(new RuntimeException($message));
}

function asMonitor(): void
{
    config()->set('telescope-lens.mode', 'monitor');
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => LENS_TOKEN, 'health_url' => 'https://shop.test/up']]);
}

// ─── Spool ───────────────────────────────────────────────────────────────────

it('keeps an event on disk when the database is not there, and records it later exactly once', function () {
    $event = lensEvent();

    Schema::connection('testing')->rename('telescope_lens_issues', 'telescope_lens_issues_gone');
    expect(app(EventTransport::class)->send($event))->toBeTrue();
    expect(app(Spool::class)->count())->toBe(1);
    Schema::connection('testing')->rename('telescope_lens_issues_gone', 'telescope_lens_issues');

    $result = app(SpoolFlusher::class)->flush();
    expect($result)->toMatchArray(['delivered' => 1, 'remaining' => 0]);
    expect((int) lensIssues()->value('occurrences'))->toBe(1);

    // The same file delivered again (a crash between recording and deleting) is not counted again.
    app(Spool::class)->write($event);
    app(SpoolFlusher::class)->flush();
    expect((int) lensIssues()->value('occurrences'))->toBe(1);
});

it('hands in what was waiting as soon as an event is recorded again', function () {
    app(Spool::class)->write(lensEvent('first, spooled'));

    app(EventTransport::class)->send(lensEvent('second, live'));

    expect(app(Spool::class)->count())->toBe(0);
    expect((int) lensIssues()->sum('occurrences'))->toBe(2);
});

it('leaves spooled events where they are while delivery still fails', function () {
    app(Spool::class)->write(lensEvent());
    Schema::connection('testing')->rename('telescope_lens_issues', 'telescope_lens_issues_gone');

    $result = app(SpoolFlusher::class)->flush();

    Schema::connection('testing')->rename('telescope_lens_issues_gone', 'telescope_lens_issues');
    expect($result)->toMatchArray(['delivered' => 0, 'remaining' => 1]);
});

it('stops accepting files when the spool is full and drops stale ones', function () {
    $spool = new Spool($this->spoolDir, maxFiles: 2, maxAgeHours: 1);

    expect($spool->write(['id' => 'a']))->toBeTrue();
    expect($spool->write(['id' => 'b']))->toBeTrue();
    expect($spool->write(['id' => 'c']))->toBeFalse();

    touch($spool->files()[0], time() - 7200);
    expect($spool->prune())->toBe(1);
    expect($spool->count())->toBe(1);
});

// ─── Fatal errors ────────────────────────────────────────────────────────────

it('writes a fatal error, an exhausted memory limit and a timeout to the spool', function () {
    $capture = fn () => new ShutdownCapture(app(Spool::class), app(Scope::class), app(Redactor::class), [
        'app' => '', 'environment' => 'testing', 'release' => app(ReleaseResolver::class), 'hostname' => 'web-1',
        'base' => base_path(), 'laravel' => '12.0', 'scrub' => false,
    ], 16);

    app(Scope::class)->breadcrumb('query', 'select * from orders');

    $oom = $capture()->handle(['type' => E_ERROR, 'message' => "Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)\nStack trace:\n#0 /srv/app/x.php", 'file' => base_path('app/Reports/Export.php'), 'line' => 88]);
    $oomElsewhere = $capture()->handle(['type' => E_ERROR, 'message' => 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 64 bytes)', 'file' => base_path('vendor/x/y.php'), 'line' => 3]);
    $timeout = $capture()->handle(['type' => E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded', 'file' => base_path('app/a.php'), 'line' => 1]);
    $fatal = $capture()->handle(['type' => E_COMPILE_ERROR, 'message' => 'Cannot redeclare foo()', 'file' => base_path('app/helpers.php'), 'line' => 12]);

    expect($capture()->handle(['type' => E_WARNING, 'message' => 'not fatal', 'file' => 'x', 'line' => 1]))->toBeNull();
    expect($capture()->handle(null))->toBeNull();

    expect($oom['class'])->toBe('PHP\\OutOfMemoryError');
    expect($oom['message'])->not->toContain('Stack trace');
    expect($oom['file'])->toBe('app/Reports/Export.php');
    expect($oom['breadcrumbs'][0]['message'])->toBe('select * from orders');
    expect($oom['fingerprint'])->toBe($oomElsewhere['fingerprint']);      // grouped by what was running
    expect($timeout['class'])->toBe('PHP\\TimeLimitExceeded');
    expect($fatal['class'])->toBe('PHP\\FatalError');
    expect(app(Spool::class)->count())->toBe(4);

    app(SpoolFlusher::class)->flush();

    expect(lensIssues()->where('type', 'fatal')->count())->toBe(3);
    expect(lensIssues()->where('exception_class', 'PHP\\OutOfMemoryError')->value('level'))->toBe('fatal');
});

// ─── Agent ───────────────────────────────────────────────────────────────────

it('sends events to the monitor in agent mode and writes nothing locally', function () {
    config()->set('telescope-lens.mode', 'agent');
    config()->set('telescope-lens.app_name', 'shop');
    config()->set('telescope-lens.agent.url', 'https://monitor.test/telescope-lens/');
    config()->set('telescope-lens.agent.token', LENS_TOKEN);
    Http::fake(['monitor.test/*' => Http::response(['accepted' => 1], 202)]);

    expect(app(EventTransport::class))->toBeInstanceOf(HttpTransport::class);
    expect(TelescopeLens::captureException(new RuntimeException('Mail to jane@example.com failed')))->toBeTrue();

    Http::assertSent(fn ($request) => $request->url() === 'https://monitor.test/telescope-lens/ingest'
        && $request->hasHeader('Authorization', 'Bearer ' . LENS_TOKEN)
        && $request['app'] === 'shop'
        && $request['events'][0]['class'] === 'RuntimeException'
        && $request['events'][0]['message'] === 'Mail to [email] failed');        // scrubbed before leaving

    expect(lensIssues()->count())->toBe(0);
    expect(app(Spool::class)->count())->toBe(0);
});

it('spools when the monitor is down, stops trying for a while, and catches up later', function () {
    config()->set('telescope-lens.mode', 'agent');
    config()->set('telescope-lens.agent.url', 'https://monitor.test/telescope-lens');
    config()->set('telescope-lens.agent.token', LENS_TOKEN);
    Http::fake(['monitor.test/*' => Http::sequence()->pushStatus(503)->push(['accepted' => 2], 202)]);

    TelescopeLens::captureMessage('first while down');
    TelescopeLens::captureMessage('second while down');

    Http::assertSentCount(1);                                   // the breaker skipped the second attempt
    expect(app(Spool::class)->count())->toBe(2);

    expect(app(SpoolFlusher::class)->flush())->toMatchArray(['delivered' => 2, 'remaining' => 0]);
    Http::assertSentCount(2);                                   // both in one batch
});

// ─── Monitor ─────────────────────────────────────────────────────────────────

describe('monitor', function () {
    beforeEach(function () {
        asMonitor();
        // Routes are registered when the provider boots, so boot it again in monitor mode.
        (function () {
            $this->registerRoutes();
        })->call(app()->getProvider(DevSarto\TelescopeLens\TelescopeLensServiceProvider::class));
    });

    it('accepts the example payload in docs/INGEST_API.md exactly as written', function () {
        $doc = file_get_contents(__DIR__ . '/../../../docs/INGEST_API.md');
        preg_match('/## `POST \/ingest`\s+```json\n(.*?)\n```/s', $doc, $m);
        $payload = json_decode($m[1] ?? '', true);
        expect($payload)->toBeArray();

        $this->postJson('/telescope-lens/ingest', $payload, ['Authorization' => 'Bearer ' . LENS_TOKEN])
            ->assertStatus(202)->assertJson(['accepted' => 1, 'rejected' => 0]);

        $issue = lensIssues()->first();
        expect($issue->exception_class)->toBe('App\\Exceptions\\PaymentFailed')
            ->and($issue->app)->toBe('shop')
            ->and($issue->last_release)->toBe('v2.4.1');
    });

    it('accepts events from a known application and files them under its name', function () {
        $event = ['app' => 'someone-else', 'entry_uuid' => 'e-1'] + lensEvent('Stripe refused');

        $this->postJson('/telescope-lens/ingest', ['environment' => 'production', 'events' => [$event, ['class' => 'Broken']]],
            ['Authorization' => 'Bearer ' . LENS_TOKEN])
            ->assertStatus(202)->assertJson(['accepted' => 1, 'rejected' => 1]);

        // The agent could not confirm and sends it again.
        $this->postJson('/telescope-lens/ingest', ['events' => [$event]], ['Authorization' => 'Bearer ' . LENS_TOKEN])->assertStatus(202);

        $issue = lensIssues()->first();
        expect($issue->app)->toBe('shop');
        expect($issue->environment)->toBe('testing');            // the event's own environment
        expect((int) $issue->occurrences)->toBe(1);
        expect(DB::connection('testing')->table('telescope_lens_apps')->where('app', 'shop')->value('last_event_at'))->not->toBeNull();
    });

    it('lets the originating app own immediate alerts without suppressing monitor storage', function () {
        config(['telescope-lens.monitor.apps.shop.alerts' => false,
            'telescope-lens.alerts.slack.webhook_url' => 'https://hooks.slack.test/x']);
        $headers = ['Authorization' => 'Bearer '.LENS_TOKEN];
        $this->postJson('/telescope-lens/ingest', ['events' => [lensEvent()]], $headers)->assertStatus(202);
        expect(lensIssues()->count())->toBe(1);
        Bus::assertNotDispatched(DevSarto\TelescopeLens\Jobs\SendIssueAlertJob::class);

        config(['telescope-lens.monitor.apps.shop.alerts' => true]);
        $this->postJson('/telescope-lens/ingest', ['events' => [['fingerprint' => sha1('other')] + lensEvent()]], $headers)->assertStatus(202);
        Bus::assertDispatchedTimes(DevSarto\TelescopeLens\Jobs\SendIssueAlertJob::class, 1);
    });

    it('refuses unknown tokens, oversized payloads and floods', function () {
        $this->postJson('/telescope-lens/ingest', ['events' => [lensEvent()]])->assertStatus(401);
        $this->postJson('/telescope-lens/ingest', ['events' => [lensEvent()]], ['Authorization' => 'Bearer nope'])->assertStatus(401);
        $this->postJson('/telescope-lens/ingest', ['events' => []], ['Authorization' => 'Bearer ' . LENS_TOKEN])->assertStatus(422);

        config()->set('telescope-lens.monitor.max_payload_kb', 1);
        $this->postJson('/telescope-lens/ingest', ['events' => [lensEvent(str_repeat('x', 1500))]], ['Authorization' => 'Bearer ' . LENS_TOKEN])->assertStatus(413);

        config()->set('telescope-lens.monitor.max_payload_kb', 512);
        config()->set('telescope-lens.monitor.rate_limit', 2);
        $headers = ['Authorization' => 'Bearer ' . LENS_TOKEN];
        $this->postJson('/telescope-lens/ingest', ['events' => [lensEvent('a'), lensEvent('b')]], $headers)->assertStatus(202);
        $this->postJson('/telescope-lens/ingest', ['events' => [lensEvent('c')]], $headers)->assertStatus(429)->assertHeader('Retry-After');

        expect(lensIssues()->count())->toBeGreaterThan(0);
    });

    it('ignores an application whose token is too short to be safe', function () {
        config()->set('telescope-lens.monitor.apps', 'shop:short,billing:billing-token-0123456789');

        $this->postJson('/telescope-lens/heartbeat', [], ['Authorization' => 'Bearer short'])->assertStatus(401);
        $this->postJson('/telescope-lens/heartbeat', ['environment' => 'production'], ['Authorization' => 'Bearer billing-token-0123456789'])->assertOk();

        expect(DB::connection('testing')->table('telescope_lens_apps')->pluck('app')->all())->toBe(['billing']);
    });

    it('notices an application that went silent, and that it came back', function () {
        $headers = ['Authorization' => 'Bearer ' . LENS_TOKEN];
        Http::fake(['shop.test/*' => Http::response('ok')]);

        $this->postJson('/telescope-lens/heartbeat', ['environment' => 'production', 'release' => 'v2', 'url' => 'https://shop.test'], $headers)->assertOk();
        expect(app(AppMonitor::class)->check()[0])->toMatchArray(['app' => 'shop', 'state' => 'up', 'changed' => false]);
        Bus::assertNotDispatched(SendAlertNoticeJob::class);

        $this->travel(10)->minutes();
        expect(app(AppMonitor::class)->check()[0])->toMatchArray(['state' => 'silent', 'changed' => true]);
        expect(app(AppMonitor::class)->check()[0])->toMatchArray(['state' => 'silent', 'changed' => false]);
        Bus::assertDispatchedTimes(SendAlertNoticeJob::class, 1);
        Bus::assertDispatched(SendAlertNoticeJob::class, fn ($job) => $job->notice['event'] === 'app.silent');

        $this->postJson('/telescope-lens/heartbeat', ['environment' => 'production'], $headers)->assertOk();
        Bus::assertDispatched(SendAlertNoticeJob::class, fn ($job) => $job->notice['event'] === 'app.recovered');
        expect(DB::connection('testing')->table('telescope_lens_apps')->value('state'))->toBe('up');
    });

    it('reports an application as down after two failed health checks', function () {
        Http::fake(['shop.test/*' => Http::sequence()->pushStatus(500)->pushStatus(500)->push('ok')]);
        $monitor = app(AppMonitor::class);

        expect($monitor->check()[0])->toMatchArray(['app' => 'shop', 'state' => 'up']);      // first failure: not yet
        Bus::assertNotDispatched(SendAlertNoticeJob::class);

        expect($monitor->check()[0])->toMatchArray(['state' => 'down', 'changed' => true]);
        Bus::assertDispatched(SendAlertNoticeJob::class, fn ($job) => $job->notice['event'] === 'app.down');

        expect($monitor->check()[0])->toMatchArray(['state' => 'up', 'changed' => true]);
        Bus::assertDispatched(SendAlertNoticeJob::class, fn ($job) => $job->notice['event'] === 'app.recovered');
    });
});

it('defers captured issues to the selected encrypted queue and deduplicates job delivery', function () {
    config(['telescope-lens.async_events' => true, 'telescope-lens.queue.connection' => 'redis',
        'telescope-lens.event_queue' => 'lens-critical', 'queue.connections.redis.driver' => 'redis']);
    Http::preventStrayRequests();
    expect(TelescopeLens::captureMessage('caught while busy'))->toBeTrue();
    expect(lensIssues()->count())->toBe(0);
    $job = Bus::dispatched(DevSarto\TelescopeLens\Jobs\DeliverEventJob::class)->sole();
    expect($job)->toBeInstanceOf(Illuminate\Contracts\Queue\ShouldBeEncrypted::class)
        ->and($job->connection)->toBe('redis')->and($job->queue)->toBe('lens-critical');
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    expect((int) lensIssues()->value('occurrences'))->toBe(1);
    Http::assertNothingSent();
});

it('spools without synchronous delivery when the configured queue fails', function () {
    config(['telescope-lens.async_events' => true, 'telescope-lens.queue.connection' => 'offline',
        'queue.connections.offline.driver' => 'redis']);
    $dispatcher = Mockery::mock(Illuminate\Contracts\Bus\QueueingDispatcher::class);
    $dispatcher->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));
    Bus::swap($dispatcher);
    expect(app(EventTransport::class)->send(lensEvent()))->toBeTrue()
        ->and(app(Spool::class)->count())->toBe(1)
        ->and(lensIssues()->count())->toBe(0);
    Bus::fake();
    expect(app(SpoolFlusher::class)->flush()['delivered'])->toBe(1)
        ->and(lensIssues()->count())->toBe(1);
});

it('keeps hybrid capture local and forwards only masked summaries outside the request', function () {
    config(['telescope-lens.forward_events' => true, 'telescope-lens.agent.url' => 'https://monitor.test/lens',
        'telescope-lens.agent.token' => LENS_TOKEN, 'telescope-lens.privacy.redact_stored' => false]);
    Http::fake(['monitor.test/*' => Http::response(['accepted' => 1], 202)]);
    $event = lensEvent('Failed for person@example.com');
    $event['request'] = ['uri' => '/private'];
    $event['context'] = ['internal' => 'confidential'];
    expect(app(EventTransport::class)->send($event))->toBeTrue();
    Http::assertNothingSent();
    expect(lensIssues()->count())->toBe(0);
    expect(app(SpoolFlusher::class)->flush()['delivered'])->toBe(1)
        ->and(lensIssues()->value('message'))->toBe('Failed for person@example.com');
    Http::assertSent(fn ($r) => $r['events'][0]['message'] === 'Failed for [email]'
        && $r['events'][0]['id'] === $event['id']
        && ! array_intersect(['request', 'context', 'line_preview', 'frames', 'breadcrumbs'], array_keys($r['events'][0])));
});

it('replays local issues across batches while the monitor is offline and retries only summaries', function () {
    config(['telescope-lens.forward_events' => true, 'telescope-lens.agent.url' => 'https://monitor.test/lens',
        'telescope-lens.agent.token' => LENS_TOKEN]);
    Http::fake(['monitor.test/*' => Http::sequence()->pushStatus(503)->pushStatus(503)->pushStatus(202)]);
    $transport = app(EventTransport::class);
    $spool = app(Spool::class);
    foreach (['first', 'second'] as $message) {
        $event = lensEvent($message.' person@example.org');
        $event['context'] = ['sensitive' => 'private'];
        $transport->send($event);
    }
    expect(app(SpoolFlusher::class)->flush(10, 1))->toMatchArray(['delivered' => 2, 'remaining' => 0])
        ->and($spool->forwarded()->count())->toBe(2)
        ->and((int) lensIssues()->sum('occurrences'))->toBe(2);
    Http::assertSentCount(1);
    foreach ($spool->forwarded()->files() as $file) {
        expect(file_get_contents($file))->not->toContain('private', 'person@example.org');
    }
    $transport->send(lensEvent('third'));
    $this->artisan('telescope-lens:spool:flush')->assertFailed();
    expect($spool->count())->toBe(0)->and($spool->forwarded()->count())->toBe(3);
    $this->artisan('telescope-lens:spool:flush')->assertSuccessful();
    expect($spool->forwarded()->count())->toBe(0)->and((int) lensIssues()->sum('occurrences'))->toBe(3);
});

it('refuses to replay local payloads to an agent destination after a mode switch', function () {
    config(['telescope-lens.async_events' => true, 'telescope-lens.agent.url' => 'https://monitor.test/lens',
        'telescope-lens.agent.token' => LENS_TOKEN]);
    Http::fake();
    app(EventTransport::class)->send(lensEvent());
    config(['telescope-lens.mode' => 'agent']);
    expect(app(SpoolFlusher::class)->flush())->toMatchArray(['remaining' => 0, 'set_aside' => 1]);
    expect(app(Spool::class)->held()->count())->toBe(1);
    Http::assertNothingSent();
});

it('keeps delivering agent events spooled after a local one it may not send', function () {
    config(['telescope-lens.agent.url' => 'https://monitor.test/lens', 'telescope-lens.agent.token' => LENS_TOKEN]);
    Http::fake(['monitor.test/*' => Http::response(['accepted' => 1], 202)]);
    $spool = app(Spool::class);
    $spool->write(['_lens_local' => true] + lensEvent('captured while standalone'));
    usleep(1000);   // file names sort by time: the local event is first in line
    $spool->write(lensEvent('captured as an agent'));

    config(['telescope-lens.mode' => 'agent']);
    app()->forgetInstance(EventTransport::class);

    expect(app(SpoolFlusher::class)->flush(10, 1))->toMatchArray(['delivered' => 1, 'remaining' => 0, 'set_aside' => 1]);
    Http::assertSent(fn ($r) => $r['events'][0]['message'] === 'captured as an agent');
    Http::assertSentCount(1);
});

it('enforces HTTPS and certificate verification outside local and test environments', function () {
    Http::fake();
    app()->instance('env', 'production');
    config(['telescope-lens.agent.token' => LENS_TOKEN, 'telescope-lens.agent.url' => 'http://monitor.test/lens']);
    expect(app(HttpTransport::class)->heartbeat([]))->toBeFalse();
    config(['telescope-lens.agent.url' => 'https://monitor.test/lens', 'telescope-lens.agent.verify_tls' => false]);
    expect(app(HttpTransport::class)->heartbeat([]))->toBeFalse();
    Http::assertNothingSent();
});

it('stores an agent event\'s time in the application\'s timezone, one instant as one value', function () {
    config()->set('app.timezone', 'Africa/Cairo');
    $normalizer = app(\DevSarto\TelescopeLens\Services\Monitor\EventNormalizer::class);
    $raw = fn (string $at) => ['class' => 'RuntimeException', 'fingerprint' => str_repeat('a', 40), 'occurred_at' => $at];

    $instant = \Carbon\CarbonImmutable::now('UTC')->subMinutes(5)->startOfSecond();
    $utc     = $normalizer->normalise($raw($instant->format('Y-m-d\TH:i:s\Z')), 'shop', 'production');
    $cairo   = $normalizer->normalise($raw($instant->setTimezone('+02:00')->format('Y-m-d\TH:i:sP')), 'shop', 'production');

    expect($utc['occurred_at'])->toBe($instant->setTimezone('Africa/Cairo')->toDateTimeString())
        ->and($cairo['occurred_at'])->toBe($utc['occurred_at']);
});
