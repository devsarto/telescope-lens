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

    config()->set('telescope-lens.browser.rate_limit_key', 1);
    sendBrowser($this, [browserEvent(), browserEvent()])->assertStatus(202);
    sendBrowser($this, [browserEvent()])->assertStatus(429)->assertHeader('Access-Control-Allow-Origin', SITE)->assertHeader('Retry-After');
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
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => TOKEN, 'public_key' => PK, 'allowed_origins' => [SITE]]]);
    config()->set('telescope-lens.browser.rate_limit_key', 1);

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
    config()->set('telescope-lens.monitor.apps', ['shop' => ['token' => TOKEN . 'abcdef', 'public_key' => TOKEN . 'abcdef', 'allowed_origins' => [SITE]]]);

    expect(app(AppRegistry::class)->browserApps())->toBe([]);
    sendBrowser($this, [browserEvent()], key: TOKEN . 'abcdef')->assertStatus(401);
});

it('files an event under the application of its key on a monitor, and on none for an agent', function () {
    config()->set('telescope-lens.mode', 'monitor');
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

it('records without a link when the request was never stored, after it has waited for it', function () {
    $job = browserJob();
    $queued = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $queued->shouldReceive('attempts')->andReturn(1);
    $queued->shouldReceive('release')->once()->with(10);
    $job->setJob($queued);

    app()->call([$job, 'handle']);
    expect(DB::table('telescope_lens_issues')->count())->toBe(0);

    // Out of waits (and with no queue at all): recorded, unlinked.
    app()->call([browserJob(), 'handle']);
    expect(DB::table('telescope_lens_issues')->count())->toBe(1)->and(DB::table('telescope_lens_issues')->value('last_batch_id'))->toBeNull();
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
