<?php

use DevSarto\TelescopeLens\Jobs\RecordBrowserEventsJob;
use DevSarto\TelescopeLens\Services\Browser\BrowserEventNormalizer;
use DevSarto\TelescopeLens\Services\Browser\RequestId;
use DevSarto\TelescopeLens\Services\Monitor\AppRegistry;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Http\Request;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;

const PK    = 'lens_pk_0123456789abcdef';
const TOKEN = 'shop-token-0123456789';
const SITE  = 'https://shop.test';
const RID   = '3f2a9c1e-7b1d-4c0e-9a55-0f6a3c9d1e22';

beforeEach(function () {
    Bus::fake();
    RateLimiter::clear('telescope-lens:browser-key:' . sha1(''));
    config()->set('telescope-lens.mode', 'standalone');
    // Laravel's own CORS layer covers `api/*` and answers "*" first. Off here so the package's headers show.
    config()->set('cors.paths', []);
    config()->set('telescope-lens.browser', [
        'public_key' => PK, 'allowed_origins' => [SITE, 'https://*.shop.test'], 'endpoint' => null,
        'rate_limit_ip' => 60, 'rate_limit_key' => 600, 'max_events' => 20,
    ]);
});

function browserEvent(array $over = []): array
{
    return $over + [
        'id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'TypeError', 'message' => 'x is undefined', 'source' => 'onerror',
        'page' => '/checkout', 'request_id' => RID,
        'frames' => [['file' => '/assets/app.3f9c1a7b.js', 'line' => 10, 'fn' => 'pay']],
    ];
}

/** As the SDK sends it: plain text, key in the query, no preflight. */
function sendBrowser($test, array $events, array $headers = ['Origin' => SITE], string $key = PK)
{
    return $test->call('POST', '/api/v1/ingest/errors?key=' . $key, [], [], [], array_merge(
        ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '203.0.113.9'],
        collect($headers)->mapWithKeys(fn ($v, $k) => ['HTTP_' . strtoupper(str_replace('-', '_', $k)) => $v])->all(),
    ), json_encode(['environment' => 'production', 'release' => 'v1', 'events' => $events]));
}

it('accepts an error from an allowed origin with 202 and queues it', function () {
    sendBrowser($this, [browserEvent()])
        ->assertStatus(202)->assertJson(['accepted' => 1, 'rejected' => 0])
        ->assertHeader('Access-Control-Allow-Origin', SITE);

    Bus::assertDispatched(RecordBrowserEventsJob::class);
});

it('refuses an unknown key, a missing or foreign origin, and an empty origin list', function () {
    sendBrowser($this, [browserEvent()], key: 'lens_pk_nope000000000000')->assertStatus(401);
    sendBrowser($this, [browserEvent()], ['Origin' => 'https://evil.test'])->assertStatus(403)->assertHeaderMissing('Access-Control-Allow-Origin');
    sendBrowser($this, [browserEvent()], [])->assertStatus(403);
    sendBrowser($this, [browserEvent()], ['Origin' => 'null'])->assertStatus(403);
    sendBrowser($this, [browserEvent()], ['Origin' => 'https://shop.test.evil.test'])->assertStatus(403);

    config()->set('telescope-lens.browser.allowed_origins', []);
    sendBrowser($this, [browserEvent()])->assertStatus(403);

    Bus::assertNotDispatched(RecordBrowserEventsJob::class);
});

it('matches wildcard origins on subdomains only', function () {
    sendBrowser($this, [browserEvent()], ['Origin' => 'https://app.shop.test'])->assertStatus(202);
    sendBrowser($this, [browserEvent()], ['Origin' => 'https://shop.test:8443'])->assertStatus(403);
    sendBrowser($this, [browserEvent()], ['Origin' => 'http://a.b.shop.test'])->assertStatus(403)->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('answers a preflight only for an allowed origin', function () {
    $this->call('OPTIONS', '/api/v1/ingest/errors?key=' . PK, [], [], [], ['HTTP_ORIGIN' => SITE])
        ->assertStatus(204)->assertHeader('Access-Control-Allow-Origin', SITE)->assertHeader('Access-Control-Allow-Methods', 'POST, OPTIONS');
    $this->call('OPTIONS', '/api/v1/ingest/errors?key=' . PK, [], [], [], ['HTTP_ORIGIN' => 'https://evil.test'])
        ->assertStatus(403)->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('allows the browser to read 413, 422 and 429 answers from an allowed origin', function () {
    config()->set('telescope-lens.monitor.max_payload_kb', 1);
    sendBrowser($this, [browserEvent(['message' => str_repeat('a', 3000)])])->assertStatus(413)->assertHeader('Access-Control-Allow-Origin', SITE);

    config()->set('telescope-lens.monitor.max_payload_kb', 512);
    sendBrowser($this, [])->assertStatus(422)->assertHeader('Access-Control-Allow-Origin', SITE);

    config()->set('telescope-lens.browser.rate_limit_key', 2);
    sendBrowser($this, [browserEvent(), browserEvent()])->assertStatus(202);
    sendBrowser($this, [browserEvent()])->assertStatus(429)->assertHeader('Access-Control-Allow-Origin', SITE)->assertHeader('Retry-After');
});

it('refuses a batch that would cross the ceiling whole, and does not count it', function () {
    config()->set('telescope-lens.browser.rate_limit_key', 3);

    sendBrowser($this, [browserEvent(), browserEvent(), browserEvent(), browserEvent()])->assertStatus(429);
    Bus::assertNotDispatched(RecordBrowserEventsJob::class);

    // Nothing was spent: the whole ceiling is still there.
    sendBrowser($this, [browserEvent(), browserEvent(), browserEvent()])->assertStatus(202)->assertJson(['accepted' => 3]);
    sendBrowser($this, [browserEvent()])->assertStatus(429);
});

it('limits each address, and a flood from one does not stop another', function () {
    config()->set('telescope-lens.browser.rate_limit_ip', 3);
    RateLimiter::clear('telescope-lens:browser-ip:' . sha1('203.0.113.9'));
    foreach (range(1, 3) as $_) {
        sendBrowser($this, [browserEvent()])->assertStatus(202);
    }
    sendBrowser($this, [browserEvent()])->assertStatus(429);

    $other = $this->call('POST', '/api/v1/ingest/errors?key=' . PK, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '198.51.100.7', 'HTTP_ORIGIN' => SITE],
        json_encode(['events' => [browserEvent()]]));
    $other->assertStatus(202);
});

it('counts wrong keys twice against the address', function () {
    config()->set('telescope-lens.browser.rate_limit_ip', 4);
    RateLimiter::clear('telescope-lens:browser-ip:' . sha1('203.0.113.9'));
    sendBrowser($this, [browserEvent()], key: 'lens_pk_nope000000000000')->assertStatus(401);
    sendBrowser($this, [browserEvent()], key: 'lens_pk_nope000000000000')->assertStatus(401);
    sendBrowser($this, [browserEvent()])->assertStatus(429);
});

it('keeps the browser budget apart from the server-side one', function () {
    config()->set('telescope-lens.mode', 'monitor');
    config()->set('telescope-lens.browser.public_key', null);
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => TOKEN, 'public_key' => PK, 'allowed_origins' => [SITE]]]);
    config()->set('telescope-lens.browser.rate_limit_key', 2);

    sendBrowser($this, [browserEvent(), browserEvent()])->assertStatus(202);
    sendBrowser($this, [browserEvent()])->assertStatus(429);

    expect(RateLimiter::tooManyAttempts('telescope-lens:ingest:shop', 600))->toBeFalse();
});

it('still enforces the origin list when the host CORS config answers "*" for api/*', function () {
    config()->set('cors', ['paths' => ['api/*'], 'allowed_origins' => ['*'], 'allowed_methods' => ['*'], 'allowed_headers' => ['*']]);

    sendBrowser($this, [browserEvent()], ['Origin' => 'https://evil.test'])->assertStatus(403);
    sendBrowser($this, [browserEvent()])->assertStatus(202);
});

it('does not let the public key act as a token on the server routes', function () {
    config()->set('telescope-lens.mode', 'monitor');
    (fn () => $this->registerRoutes())->call(app()->getProvider(\DevSarto\TelescopeLens\TelescopeLensServiceProvider::class));
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => TOKEN, 'public_key' => PK, 'allowed_origins' => [SITE]]]);

    $this->postJson('/telescope-lens/ingest', ['events' => [['class' => 'X', 'fingerprint' => sha1('x')]]], ['Authorization' => 'Bearer ' . PK])->assertStatus(401);
    $this->postJson('/telescope-lens/heartbeat', [], ['Authorization' => 'Bearer ' . PK])->assertStatus(401);
});

it('ignores a public key equal to the token, and the token does not work as a browser key', function () {
    config()->set('telescope-lens.mode', 'monitor');
    config()->set('telescope-lens.browser.public_key', null);
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => TOKEN . 'abcdef', 'public_key' => TOKEN . 'abcdef', 'allowed_origins' => [SITE]]]);

    expect(app(AppRegistry::class)->browserApps())->toBe([]);
    sendBrowser($this, [browserEvent()], key: TOKEN . 'abcdef')->assertStatus(401);
});

it('files an event under the application of its key on a monitor, and on none for an agent', function () {
    config()->set('telescope-lens.mode', 'monitor');
    config()->set('telescope-lens.browser.public_key', null);
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => TOKEN, 'public_key' => PK, 'allowed_origins' => [SITE]]]);
    sendBrowser($this, [browserEvent()])->assertStatus(202);
    Bus::assertDispatched(RecordBrowserEventsJob::class, fn ($job) => (function () { return $this->events[0]['app']; })->call($job) === 'shop');

    config()->set('telescope-lens.mode', 'agent');
    sendBrowser($this, [browserEvent()])->assertStatus(401);
});

it('rejects events it cannot use and counts them', function () {
    sendBrowser($this, [browserEvent(), 'not an event', ['frames' => []]])->assertStatus(202)->assertJson(['accepted' => 1, 'rejected' => 2]);
});

it('reads a body that is not JSON as no events', function () {
    $this->call('POST', '/api/v1/ingest/errors?key=' . PK, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => SITE], '{{{')->assertStatus(422);
});

// ─── Normalising ─────────────────────────────────────────────────────────────

it('scrubs again on the server and groups one bug across deploys', function () {
    $n = app(BrowserEventNormalizer::class);
    $a = $n->normalise(browserEvent(['message' => 'Order 4812 failed token=abcdefghijk', 'page' => 'https://shop.test/orders/4812?email=a@b.co#x',
        'frames' => [['file' => 'https://shop.test/assets/app.3f9c1a7b.js?sid=SECRET', 'line' => 10]]]), '', 'production', null, 'UA');
    $b = $n->normalise(browserEvent(['message' => 'Order 77 failed token=zzzzzzzzzzz',
        'frames' => [['file' => '/assets/app.9d8e7f6a.js', 'line' => 999]]]), '', 'production', null, 'UA');

    expect($a['fingerprint'])->toBe($b['fingerprint'])
        ->and($a['message'])->not->toContain('abcdefghijk')
        ->and($a['culprit'])->toBe('browser /orders/:id')
        ->and($a['frames'][0]['file'])->toBe('/assets/app.3f9c1a7b.js')
        ->and(json_encode($a))->not->toContain('SECRET')->not->toContain('a@b.co')
        ->and($a['tags'])->toBe(['runtime' => 'browser', 'source' => 'onerror'])
        ->and($a['_request_id'])->toBe(RID);

    $c = $n->normalise(browserEvent(['type' => 'RangeError']), '', 'production', null, null);
    expect($c['fingerprint'])->not->toBe($b['fingerprint']);
});

it('drops a request id that is not a uuid', function () {
    $event = app(BrowserEventNormalizer::class)->normalise(browserEvent(['request_id' => "x' OR 1=1"]), '', 'production', null, null);
    expect($event['_request_id'])->toBeNull()->and($event['context'])->not->toHaveKey('request_id');
});

// ─── Job: recording and the link to the backend request ─────────────────────

function browserJob(array $over = []): RecordBrowserEventsJob
{
    $event = app(BrowserEventNormalizer::class)->normalise(browserEvent($over), '', 'production', 'v1', 'UA');

    return new RecordBrowserEventsJob([$event], false);
}

function storeRequestEntry(string $uuid = 'aaaaaaaa-0000-0000-0000-000000000001', string $batch = 'bbbbbbbb-0000-0000-0000-000000000001'): void
{
    DB::table('telescope_entries')->insert(['sequence' => random_int(1, 1e9), 'uuid' => $uuid, 'batch_id' => $batch, 'family_hash' => null,
        'should_display_on_index' => true, 'type' => 'request', 'content' => '{}', 'created_at' => now()]);
    DB::table('telescope_entries_tags')->insert(['entry_uuid' => $uuid, 'tag' => RequestId::tag(RID)]);
}

it('records the error as an issue linked to its request timeline', function () {
    storeRequestEntry();
    app()->call([browserJob(), 'handle']);

    $occurrence = DB::table('telescope_lens_issue_events')->first() ?? DB::table('telescope_lens_issues')->first();
    expect(DB::table('telescope_lens_issues')->count())->toBe(1)
        ->and(DB::table('telescope_lens_issues')->value('last_batch_id'))->toBe('bbbbbbbb-0000-0000-0000-000000000001')
        ->and(DB::table('telescope_lens_issues')->value('last_entry_uuid'))->toBe('aaaaaaaa-0000-0000-0000-000000000001');
});

/** A queue connection by the name an application gave it, on the driver that decides what it is. */
function queueConnection(string $name, string $driver): void
{
    config()->set("queue.connections.{$name}", ['driver' => $driver]);
    config()->set('telescope-lens.queue.connection', $name);
}

/** A job as a worker holds it: on this attempt, with the connection it came from. */
function heldBy(RecordBrowserEventsJob $job, int $attempt, string $connection, bool $expectRelease): void
{
    $queued = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $queued->shouldReceive('attempts')->andReturn($attempt);
    $queued->shouldReceive('getConnectionName')->andReturn($connection);
    $expectRelease ? $queued->shouldReceive('release')->once()->with(10) : $queued->shouldReceive('release')->never();
    $job->setJob($queued);
}

it('waits twice for a request on a real queue, then records without the link', function () {
    queueConnection('requests-db', 'database');

    foreach ([1, 2] as $attempt) {
        $job = browserJob();
        heldBy($job, $attempt, 'requests-db', expectRelease: true);
        app()->call([$job, 'handle']);
        expect(DB::table('telescope_lens_issues')->count())->toBe(0);
    }

    $job = browserJob();
    heldBy($job, 3, 'requests-db', expectRelease: false);
    app()->call([$job, 'handle']);

    expect(DB::table('telescope_lens_issues')->count())->toBe(1)
        ->and(DB::table('telescope_lens_issues')->value('last_batch_id'))->toBeNull();
});

it('keeps three attempts at recording after the waits for the link', function () {
    expect((new RecordBrowserEventsJob([], false))->tries)->toBe(5);
});

it('records at once, unlinked, on the sync driver whatever its connection is called', function () {
    queueConnection('my-own-sync', 'sync');

    $job = browserJob();
    heldBy($job, 1, 'my-own-sync', expectRelease: false);
    app()->call([$job, 'handle']);

    expect(DB::table('telescope_lens_issues')->count())->toBe(1)
        ->and(DB::table('telescope_lens_issues')->value('last_batch_id'))->toBeNull();
});

it('does not wait for the requests of a monitor\'s other applications, whose Telescope is elsewhere', function () {
    queueConnection('requests-db', 'database');
    storeRequestEntry(); // same id, but this monitor's own entry is not the shop's

    $event = app(BrowserEventNormalizer::class)->normalise(browserEvent(), 'shop', 'production', 'v1', 'UA');
    $job = new RecordBrowserEventsJob([$event], false);
    heldBy($job, 1, 'requests-db', expectRelease: false);
    app()->call([$job, 'handle']);

    expect(DB::table('telescope_lens_issues')->count())->toBe(1)
        ->and(DB::table('telescope_lens_issues')->value('last_batch_id'))->toBeNull();
});

it('links only to an entry that is a request', function () {
    // A tag cannot outlive its entry: Telescope's foreign key (enforced on MySQL and PostgreSQL) forbids it.
    DB::table('telescope_entries')->insert(['sequence' => 9, 'uuid' => 'cccccccc-0000-0000-0000-000000000009', 'batch_id' => 'b', 'family_hash' => null,
        'should_display_on_index' => true, 'type' => 'query', 'content' => '{}', 'created_at' => now()]);
    DB::table('telescope_entries_tags')->insert(['entry_uuid' => 'cccccccc-0000-0000-0000-000000000009', 'tag' => RequestId::tag(RID)]);

    expect(app(\DevSarto\TelescopeLens\Services\Browser\RequestLink::class)->find(RID))->toBeNull(); // an entry that is not a request
});

it('does not count a retried job twice', function () {
    $job = browserJob();
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect((int) DB::table('telescope_lens_issues')->value('occurrences'))->toBe(1);
});

// ─── The request id and @lensErrors ──────────────────────────────────────────

it('prints the key, one request id per request and the script', function () {
    $request = Request::create('/page');
    $this->app->instance('request', $request);

    $html = Blade::render('@lensErrors') . Blade::render('@lensErrors');
    preg_match_all('/"requestId":"([0-9a-f-]{36})"/', $html, $m);

    expect($m[1])->toHaveCount(2)->and($m[1][0])->toBe($m[1][1])->and($m[1][0])->toBe(RequestId::for($request))
        ->and($html)->toContain('"key":"' . PK . '"')->toContain('addEventListener(\'unhandledrejection\'');
});

it('prints nothing without a key, and puts a nonce on both scripts', function () {
    config()->set('telescope-lens.browser.public_key', null);
    expect(trim(Blade::render('@lensErrors')))->toBe('');

    config()->set('telescope-lens.browser.public_key', PK);
    expect(substr_count(Blade::render("@lensErrors('abc')"), 'nonce="abc"'))->toBe(2);
});

it('cannot be broken out of by a hostile release name', function () {
    config()->set('telescope-lens.release', '</script><script>alert(1)</script>');
    app()->forgetInstance(\DevSarto\TelescopeLens\Services\ReleaseResolver::class);
    app()->forgetInstance(\DevSarto\TelescopeLens\Services\Browser\BrowserSdk::class);

    expect(Blade::render('@lensErrors'))->not->toContain('<script>alert(1)');
});

it('tags the request entry with the id, and only request entries', function () {
    $request = Request::create('/page');
    $this->app->instance('request', $request);
    $id = RequestId::for($request);

    $callbacks = (new ReflectionClass(\Laravel\Telescope\Telescope::class))->getProperty('tagUsing')->getValue();
    $tags = collect($callbacks)->flatMap(fn ($cb) => $cb(IncomingEntry::make([])->type(EntryType::REQUEST)))->all();
    $other = collect($callbacks)->flatMap(fn ($cb) => $cb(IncomingEntry::make([])->type(EntryType::QUERY)))->all();

    expect($tags)->toContain(RequestId::tag($id))->and($other)->not->toContain(RequestId::tag($id));
});

// ─── A field of the wrong type is absent, never cast ─────────────────────────

/** What the SDK would send, with any shape the test needs: raw, as a client that is not the SDK would. */
function sendRaw($test, array $body, string $query = 'key=' . PK)
{
    return $test->call('POST', '/api/v1/ingest/errors?' . $query, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => SITE, 'REMOTE_ADDR' => '203.0.113.9'], json_encode($body));
}

it('answers 202, with honest counts, to fields of the wrong type in a mixed batch', function () {
    $body = ['environment' => ['x'], 'release' => ['y'], 'events' => [
        browserEvent(['type' => ['TypeError']]),
        browserEvent(['message' => ['m'], 'type' => 'TypeError']),
        ['message' => ['m'], 'type' => ['t']],
        browserEvent(['frames' => [['file' => '/a.js', 'line' => ['x']], 'junk', ['file' => ['/b.js']], ['file' => '/c.js', 'line' => '12abc', 'fn' => ['x']]]]),
        browserEvent(['id' => ['x'], 'page' => ['/p'], 'request_id' => ['x'], 'source' => ['onerror'], 'occurred_at' => ['x']]),
    ]];

    sendRaw($this, $body)->assertStatus(202)->assertJson(['accepted' => 4, 'rejected' => 1])->assertHeader('Access-Control-Allow-Origin', SITE);
    Bus::assertDispatched(RecordBrowserEventsJob::class);
});

it('treats an array where the key belongs as an unknown key, not as a crash', function () {
    $this->call('POST', '/api/v1/ingest/errors?key[]=x', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => SITE], json_encode(['events' => [browserEvent()]]))->assertStatus(401);
});

it('takes a frame line only when it is a whole number in range', function () {
    $event = app(BrowserEventNormalizer::class)->normalise(browserEvent(['frames' => [
        ['file' => '/a.js', 'line' => ['x']], ['file' => '/b.js', 'line' => '12abc'], ['file' => '/c.js', 'line' => 99999999999],
        ['file' => '/d.js', 'line' => '42'], ['file' => '/e.js', 'line' => 7], ['file' => '/f.js', 'line' => -3],
    ]]), '', 'production', null, null);

    expect(array_column($event['frames'], 'line'))->toBe([null, null, null, 42, 7, null]);
});

it('keeps the environment and release it files under to what they may contain', function () {
    $body = ['environment' => "pro\nduction<script>", 'release' => str_repeat('v', 300) . "\n<b>", 'events' => [browserEvent()]];
    sendRaw($this, $body)->assertStatus(202);

    Bus::assertDispatched(RecordBrowserEventsJob::class, function ($job) {
        $event = (fn () => $this->events[0])->call($job);

        return $event['release'] === str_repeat('v', 100) && $event['environment'] === 'testing';
    });
});

// ─── Environments and alerts are the server's to decide ──────────────────────

function dispatchedEvent(): array
{
    $job = Bus::dispatched(RecordBrowserEventsJob::class)->first();

    return (fn () => ['event' => $this->events[0], 'alerts' => $this->alerts])->call($job);
}

it('files this application\'s own browsers under its own environment, whatever they say', function () {
    sendRaw($this, ['environment' => 'production', 'events' => [browserEvent()]])->assertStatus(202);

    expect(dispatchedEvent()['event']['environment'])->toBe((string) app()->environment());
});

it('lets the browsers of a monitor\'s application name only the environments configured for it', function () {
    config()->set('telescope-lens.mode', 'monitor');
    config()->set('telescope-lens.browser.public_key', null);
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => TOKEN, 'public_key' => PK, 'allowed_origins' => [SITE], 'environments' => ['production', 'staging']]]);

    sendRaw($this, ['environment' => 'staging', 'events' => [browserEvent()]])->assertStatus(202);
    expect(dispatchedEvent()['event']['environment'])->toBe('staging');

    Bus::fake();
    sendRaw($this, ['environment' => 'qa-secret-env', 'events' => [browserEvent()]])->assertStatus(202);
    expect(dispatchedEvent()['event']['environment'])->toBe('production', 'the first configured');
});

it('alerts for browser errors only when asked to', function () {
    sendRaw($this, ['events' => [browserEvent()]])->assertStatus(202);
    expect(dispatchedEvent()['alerts'])->toBeFalse();

    Bus::fake();
    config()->set('telescope-lens.browser.alerts', true);
    sendRaw($this, ['events' => [browserEvent()]])->assertStatus(202);
    expect(dispatchedEvent()['alerts'])->toBeTrue();

    Bus::fake();
    config()->set('telescope-lens.mode', 'monitor');
    config()->set('telescope-lens.browser.public_key', null);
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => TOKEN, 'public_key' => PK, 'allowed_origins' => [SITE], 'alerts' => true]]);
    sendRaw($this, ['events' => [browserEvent()]])->assertStatus(202);
    expect(dispatchedEvent()['alerts'])->toBeFalse('the application\'s server alerts are not its browsers\'');

    Bus::fake();
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => TOKEN, 'public_key' => PK, 'allowed_origins' => [SITE], 'browser_alerts' => true]]);
    sendRaw($this, ['events' => [browserEvent()]])->assertStatus(202);
    expect(dispatchedEvent()['alerts'])->toBeTrue();
});

// ─── Keys: ambiguity and private tokens fail closed ──────────────────────────

it('gives a key two applications share to neither, whichever is configured first', function () {
    config()->set('telescope-lens.mode', 'monitor');
    $a = ['token' => TOKEN . 'aaaaaaa', 'public_key' => PK, 'allowed_origins' => [SITE]];
    $b = ['token' => TOKEN . 'bbbbbbb', 'public_key' => PK, 'allowed_origins' => [SITE]];

    foreach ([['one' => $a, 'two' => $b], ['two' => $b, 'one' => $a]] as $apps) {
        config()->set('telescope-lens.monitor.apps', $apps);
        expect(app(AppRegistry::class)->browserApps())->toBe([]);
        sendBrowser($this, [browserEvent()])->assertStatus(401);
        expect(trim(Blade::render('@lensErrors')))->toBe('');
    }

    // The monitor's own application may not take over a key an application has, either.
    config()->set('telescope-lens.monitor.apps', ['one' => $a]);
    config()->set('telescope-lens.browser.public_key', PK);
    expect(app(AppRegistry::class)->browserApps())->toBe([]);
});

it('never accepts or prints a private token as a browser key', function () {
    $agentToken = 'agent-token-0123456789abcdef';
    config()->set('telescope-lens.mode', 'monitor');
    config()->set('telescope-lens.browser.public_key', null);
    config()->set('telescope-lens.agent.token', $agentToken);
    config()->set('telescope-lens.monitor.apps', [
        'shop'    => ['token' => TOKEN, 'public_key' => PK, 'allowed_origins' => [SITE]],
        'billing' => ['token' => TOKEN . 'bbbbbbb', 'public_key' => TOKEN, 'allowed_origins' => [SITE]],   // another application's token
    ]);
    expect(array_keys(app(AppRegistry::class)->browserApps()))->toBe(['shop']);
    sendBrowser($this, [browserEvent()], key: TOKEN)->assertStatus(401);

    config()->set('telescope-lens.monitor.apps', []);
    config()->set('telescope-lens.browser.public_key', $agentToken);
    expect(app(AppRegistry::class)->browserApps())->toBe([]);
    expect(trim(Blade::render('@lensErrors')))->toBe('');

    config()->set('telescope-lens.mode', 'agent');
    expect(trim(Blade::render('@lensErrors')))->toBe('', 'an agent\'s own token is not a page key');
    expect(Blade::render('@lensErrors'))->not->toContain($agentToken);
});

it('serves the monitor\'s own pages under the empty application, with its own origins', function () {
    config()->set('telescope-lens.mode', 'monitor');
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => TOKEN, 'public_key' => 'lens_pk_shop00000000000', 'allowed_origins' => ['https://shop.example']]]);

    expect(array_keys(app(AppRegistry::class)->browserApps()))->toEqualCanonicalizing(['shop', '']);
    expect(Blade::render('@lensErrors'))->toContain('"key":"' . PK . '"');

    sendBrowser($this, [browserEvent()])->assertStatus(202);
    expect((fn () => $this->events[0]['app'])->call(Bus::dispatched(RecordBrowserEventsJob::class)->first()))->toBe('');

    // The shop's key and origins stay the shop's.
    sendBrowser($this, [browserEvent()], key: 'lens_pk_shop00000000000')->assertStatus(403);
    sendBrowser($this, [browserEvent()], ['Origin' => 'https://shop.example'], 'lens_pk_shop00000000000')->assertStatus(202);
});

it('lets an agent print the key its monitor gave it, and nothing else about the monitor', function () {
    config()->set('telescope-lens.mode', 'agent');
    config()->set('telescope-lens.agent.token', 'agent-token-0123456789abcdef');

    expect(Blade::render('@lensErrors'))->toContain('"key":"' . PK . '"');
    expect(app(AppRegistry::class)->browserApps())->toBe([]);
});

// ─── Sanitising: whoever the sender is ───────────────────────────────────────

dataset('scrub-cases', fn () => collect(json_decode(file_get_contents(__DIR__ . '/../../js/scrub-cases.json'), true))
    ->mapWithKeys(fn ($case) => [$case['name'] => [$case]])->all());

/** Everything this package stored about issues, as one string to look in. */
function storedIssueData(): string
{
    $dump = '';
    foreach (['telescope_lens_issues', 'telescope_lens_issue_events', 'telescope_lens_issue_tags', 'telescope_lens_releases', 'telescope_lens_seen_events'] as $table) {
        if (\Illuminate\Support\Facades\Schema::hasTable($table)) {
            $dump .= "\n" . json_encode(DB::table($table)->get()->all());
        }
    }

    return $dump;
}

it('keeps what the shared cases forbid out of every stored field, for a sender that is not the SDK', function (array $case) {
    $input = $case['input'];

    sendBrowser($this, [browserEvent([
        'message' => $input, 'type' => 'TypeError', 'page' => '/p?x=' . rawurlencode($input),
        'frames'  => [['file' => '/assets/app.js', 'line' => 1, 'fn' => $input]],
    ])], ['Origin' => SITE, 'User-Agent' => $input])->assertStatus(202);

    // Before the queue (what was dispatched), and after it (what was stored).
    $job = Bus::dispatched(RecordBrowserEventsJob::class)->first();
    $queued = json_encode((fn () => $this->events)->call($job), JSON_UNESCAPED_SLASHES);
    expect($queued)->toContain('"app":""');

    app()->call([$job, 'handle']);
    $stored = storedIssueData();
    expect($stored)->toContain('TypeError');

    foreach ($case['forbidden'] as $forbidden) {
        expect($queued)->not->toContain($forbidden);
        expect($stored)->not->toContain($forbidden);
    }
})->with('scrub-cases');

it('removes credentials, queries, fragments, protocol-relative hosts, encoded secrets and opaque schemes from paths', function () {
    $paths = [
        'https://user:pw@shop.test/a/b?x=1#f'      => '/a/b',
        '//cdn.test/a/b?sid=1'                      => '/a/b',
        '/x/%3Ftoken%3Dabc'                         => '/x/:id',
        '/x/%253Ftoken%253Dabc'                     => '/x/:id',
        '/u/jane@example.com'                       => '/u/:id',
        '/s/eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.abc' => '/s/:id',
        '/h/d41d8cd98f00b204e9800998ecf8427e'       => '/h/:id',
        'data:text/plain,secret'                    => '',
        'blob:https://shop.test/3f2a'               => '',
        'javascript:alert(1)'                       => '',
        '/assets/app.3f9c1a7b.js'                   => '/assets/app.3f9c1a7b.js',
    ];

    foreach ($paths as $url => $expected) {
        expect(\DevSarto\TelescopeLens\Services\Browser\UrlScrubber::path($url))->toBe($expected, $url);
    }
});

it('keeps an event\'s identity: not masked, yet its own to the application and the browser runtime', function () {
    $n  = app(BrowserEventNormalizer::class);
    $id = fn (string $app, string $given) => $n->normalise(browserEvent(['id' => $given]), $app, 'production', null, null)['id'];

    // Ids that look like secrets are still told apart.
    expect($id('', 'd41d8cd98f00b204e9800998ecf8427e'))->not->toBe($id('', 'd41d8cd98f00b204e9800998ecf8427f'))
        ->and($id('', 'eyJhbGciOiJIUzI1NiJ.a'))->not->toBe($id('', 'eyJhbGciOiJIUzI1NiJ.b'));

    // Stable, and per application.
    expect($id('', 'aaaaaaaa-0000'))->toBe($id('', 'aaaaaaaa-0000'))
        ->and($id('shop', 'aaaaaaaa-0000'))->not->toBe($id('billing', 'aaaaaaaa-0000'))
        ->and($id('', 'aaaaaaaa-0000'))->toStartWith('br:');

    // Not an id at all: one is made, and no two are alike.
    expect($id('', 'x'))->not->toBe($id('', 'x'));
});

it('counts a browser event once, per application, and apart from a server event with the same id', function () {
    $record = fn (string $app, string $given) => app()->call([new RecordBrowserEventsJob([
        app(BrowserEventNormalizer::class)->normalise(browserEvent(['id' => $given, 'request_id' => null]), $app, 'production', null, null),
    ], false), 'handle']);

    $record('shop', 'same-client-id-1');
    $record('shop', 'same-client-id-1');       // a delivery twice: counted once
    $record('billing', 'same-client-id-1');    // another application's id: its own
    expect(DB::table('telescope_lens_issues')->count())->toBe(2)
        ->and((int) DB::table('telescope_lens_issues')->sum('occurrences'))->toBe(2);

    // A server event that happens to carry the same text as an id is not the browser's.
    $server = app(\DevSarto\TelescopeLens\Services\Monitor\EventNormalizer::class)
        ->normalise(['id' => 'same-client-id-1', 'class' => 'X', 'fingerprint' => sha1('x'), 'message' => 'm'], 'shop', 'production');
    expect(app(\DevSarto\TelescopeLens\Services\Issues\IssueRecorder::class)->recordEvent($server, alert: false, dedupe: true))->toBeTrue();
    expect(DB::table('telescope_lens_issues')->count())->toBe(3);
});

// ─── Time ────────────────────────────────────────────────────────────────────

it('stores one instant as one local time and one hourly bucket, however its offset is written', function () {
    $previous = date_default_timezone_get();
    date_default_timezone_set('Africa/Cairo');
    config()->set('app.timezone', 'Africa/Cairo');
    \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-18 12:30:00', 'Africa/Cairo'));

    try {
        $n = app(BrowserEventNormalizer::class);
        $utc    = $n->normalise(browserEvent(['occurred_at' => '2026-12-18T10:00:00Z', 'request_id' => null]), '', 'production', null, null);
        $offset = $n->normalise(browserEvent(['occurred_at' => '2026-12-18T12:00:00+02:00', 'request_id' => null]), '', 'production', null, null);

        expect($utc['occurred_at'])->toBe('2026-12-18 12:00:00')->and($offset['occurred_at'])->toBe('2026-12-18 12:00:00');

        app()->call([new RecordBrowserEventsJob([$utc, $offset], false), 'handle']);
        $buckets = DB::table('telescope_lens_issue_stats')->get();
        expect($buckets)->toHaveCount(1)
            ->and($buckets[0]->bucket)->toBe('2026-12-18 12:00:00')->and((int) $buckets[0]->count)->toBe(2);

        // Not a time, or a time the sender's clock cannot have meant: now.
        $now = '2026-12-18 12:30:00';
        foreach (['not a time', '2026-12-18T10:36:00Z', '2026-12-10T10:00:00Z', ''] as $given) {
            expect($n->normalise(browserEvent(['occurred_at' => $given, 'request_id' => null]), '', 'production', null, null)['occurred_at'])->toBe($now, $given);
        }
        expect($n->normalise(browserEvent(['occurred_at' => '2026-12-18T10:33:00Z', 'request_id' => null]), '', 'production', null, null)['occurred_at'])->toBe('2026-12-18 12:33:00', 'within five minutes ahead');
    } finally {
        \Carbon\Carbon::setTestNow();
        date_default_timezone_set($previous);
    }
});

// ─── Grouping ────────────────────────────────────────────────────────────────

it('groups one bug across deploys but not different files or functions', function () {
    $fingerprint = fn (string $file, ?string $fn = 'pay') => app(BrowserEventNormalizer::class)
        ->normalise(browserEvent(['frames' => [['file' => $file, 'line' => 1, 'fn' => $fn]]]), '', 'production', null, null)['fingerprint'];

    $same = [
        '/assets/app.3f9c1a7b.js', '/assets/app.9d8e7f6a.js', '/assets/app-Bx12Zk9q.js', '/assets/app-BxYzAbCd.js',
        '/assets/app.0123456789abcdef0123456789abcdef.js', '/assets/app.js',
    ];
    foreach ($same as $file) {
        expect($fingerprint($file))->toBe($fingerprint('/assets/app.js'), $file);
    }

    // Descriptive parts of a name are not hashes.
    expect($fingerprint('/assets/some-feature-checkout.js'))->not->toBe($fingerprint('/assets/some-feature-payments.js'))
        ->and($fingerprint('/assets/vendor-chunk.js'))->not->toBe($fingerprint('/assets/vendor-other.js'))
        ->and($fingerprint('/assets/app.min.js'))->not->toBe($fingerprint('/assets/app.js'));

    // The function tells two errors of one file apart; a number in its name does not.
    expect($fingerprint('/assets/app.js', 'pay'))->not->toBe($fingerprint('/assets/app.js', 'refund'))
        ->and($fingerprint('/assets/app.js', 'step12'))->toBe($fingerprint('/assets/app.js', 'step7'));
});

it('drops an event whose stack is only a browser extension\'s, and keeps the application\'s frames of a mixed one', function () {
    $body = ['events' => [
        browserEvent(['frames' => [['file' => 'chrome-extension://abcdef/content.js', 'line' => 1], ['file' => 'moz-extension://1234/inject.js', 'line' => 2]]]),
        browserEvent(['frames' => [['file' => 'chrome-extension://abcdef/content.js', 'line' => 1], ['file' => 'https://shop.test/assets/app.js', 'line' => 9, 'fn' => 'pay']]]),
        browserEvent(['frames' => []]),
    ]];

    sendRaw($this, $body)->assertStatus(202)->assertJson(['accepted' => 2, 'rejected' => 1]);

    $events = (fn () => $this->events)->call(Bus::dispatched(RecordBrowserEventsJob::class)->first());
    expect($events[0]['frames'])->toHaveCount(1)
        ->and($events[0]['frames'][0]['file'])->toBe('/assets/app.js')
        ->and($events[0]['file'])->toBe('/assets/app.js');
});

// ─── Recording: one transaction, alerts after it ─────────────────────────────

/** An alert dispatcher that says where it was called from: inside a transaction or not. */
function watchAlerts(): object
{
    $watch = new class extends \DevSarto\TelescopeLens\Services\Alerts\AlertDispatcher {
        public array $levels = [];

        public function evaluate(object $issue, bool $isNew, bool $regressed, string $occurredAt, array $tags = [], bool $woke = false): void
        {
            $this->levels[] = DB::connection('testing')->transactionLevel();
        }
    };
    app()->instance(\DevSarto\TelescopeLens\Services\Alerts\AlertDispatcher::class, $watch);
    app()->forgetInstance(\DevSarto\TelescopeLens\Services\Issues\IssueRecorder::class);

    return $watch;
}

it('tells of a new issue after it is committed, and once', function () {
    $watch = watchAlerts();
    $base  = DB::connection('testing')->transactionLevel();

    $event = app(BrowserEventNormalizer::class)->normalise(browserEvent(['request_id' => null]), '', 'production', null, null);
    app()->call([new RecordBrowserEventsJob([$event], true), 'handle']);
    app()->call([new RecordBrowserEventsJob([$event], true), 'handle']);   // the same delivery again

    expect($watch->levels)->toBe([$base]);
});

it('accepts and counts once an event whose detail rows keep failing, as the legacy ingest always did', function () {
    $watch = watchAlerts();
    $event = app(BrowserEventNormalizer::class)->normalise(browserEvent(['request_id' => null]), '', 'production', null, null);
    $recorder = app(\DevSarto\TelescopeLens\Services\Issues\IssueRecorder::class);

    // The last write of an occurrence is its tag counts: without the table it fails every time. The
    // one-transaction attempt is rolled back whole, and the event is then recorded as the legacy
    // ingest, the spool replay and this job recorded it before: counted, detail missing, accepted.
    \Illuminate\Support\Facades\Schema::connection('testing')->drop('telescope_lens_issue_tags');

    expect($recorder->recordEvent($event, alert: true, dedupe: true))->toBeTrue()
        ->and((int) DB::table('telescope_lens_issues')->value('occurrences'))->toBe(1)
        ->and(DB::table('telescope_lens_seen_events')->count())->toBe(1);

    // A delivery that comes again is not counted again, and is not an error to the sender.
    expect($recorder->recordEvent($event, alert: true, dedupe: true))->toBeTrue()
        ->and((int) DB::table('telescope_lens_issues')->value('occurrences'))->toBe(1);
});

it('records an event whose best-effort write fails with a database error, even where a failed statement aborts the transaction', function () {
    $event = app(BrowserEventNormalizer::class)->normalise(browserEvent(['request_id' => null]), '', 'production', 'v1', null);

    // The release list is written after the count and its failure is swallowed. On PostgreSQL that
    // statement aborts the transaction the event is in; the event must still be recorded.
    \Illuminate\Support\Facades\Schema::connection('testing')->drop('telescope_lens_releases');

    expect(app(\DevSarto\TelescopeLens\Services\Issues\IssueRecorder::class)->recordEvent($event, alert: true, dedupe: true))->toBeTrue()
        ->and((int) DB::table('telescope_lens_issues')->value('occurrences'))->toBe(1)
        ->and(DB::table('telescope_lens_issue_events')->count())->toBe(1)
        ->and(DB::table('telescope_lens_seen_events')->count())->toBe(1);
});

it('counts the events of a batch that were recorded once, when the rest of the batch is delivered again', function () {
    $good  = app(BrowserEventNormalizer::class)->normalise(browserEvent(['request_id' => null, 'message' => 'first problem']), '', 'production', null, null);
    $other = app(BrowserEventNormalizer::class)->normalise(browserEvent(['request_id' => null, 'message' => 'second problem']), '', 'production', null, null);

    // The second event has nothing the recorder can use: the first stands, and the delivery that follows does not count it again.
    $bad = ['class' => '', 'fingerprint' => 'x'] + $other;
    app()->call([new RecordBrowserEventsJob([$good, $bad], false), 'handle']);
    app()->call([new RecordBrowserEventsJob([$good, $other], false), 'handle']);

    expect(DB::table('telescope_lens_issues')->count())->toBe(2)
        ->and((int) DB::table('telescope_lens_issues')->sum('occurrences'))->toBe(2);
});

it('does not change what ordinary capture does', function () {
    $watch = watchAlerts();
    $base  = DB::connection('testing')->transactionLevel();

    $recorder = app(\DevSarto\TelescopeLens\Services\Issues\IssueRecorder::class);
    $event    = app(\DevSarto\TelescopeLens\Services\Monitor\EventNormalizer::class)
        ->normalise(['id' => 'server-event-1', 'class' => 'X', 'fingerprint' => sha1('x'), 'message' => 'm'], '', 'production');

    expect($recorder->recordEvent($event))->toBeTrue()
        ->and($recorder->recordEvent($event))->toBeTrue();   // no dedupe asked: counted again, as before

    expect((int) DB::table('telescope_lens_issues')->value('occurrences'))->toBe(2)
        ->and(DB::table('telescope_lens_seen_events')->count())->toBe(0)
        ->and($watch->levels)->toBe([$base, $base]);
});
