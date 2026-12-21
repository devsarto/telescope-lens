<?php

require_once __DIR__ . '/../Queue/WorkerHarness.php';

use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use DevSarto\TelescopeLens\Services\Issues\Capture\CaptureRegistrar;
use DevSarto\TelescopeLens\Services\OverviewReport;
use DevSarto\TelescopeLens\Services\Performance\HourlyRollup;
use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use DevSarto\TelescopeLens\Services\Performance\WorkRollup;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ChildJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FailingJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;

/*
 * The pages' recording with the listeners in the order a deployed application has them:
 * Lens's provider boots before Telescope's (package discovery goes by name), so Lens hears
 * the end of a job before Telescope stores the job's batch. And the pages' limits: what they
 * keep out, what they cut, and what they answer to a request they do not understand.
 */

beforeEach(function () {
    config(['telescope-lens.performance.enabled' => true, 'telescope-lens.performance.slow_request_ms' => 0]);
    (fn () => $this->performance())->call(new CaptureRegistrar($this->app));
    bootRealQueue($this->app);
    app(PerformanceRecorder::class)->reset();   // creating the queue's tables is not the application's work
});

afterEach(fn () => tearDownRealQueue());

function deployedQueue(Closure $dispatch): void
{
    Telescope::startRecording(false);
    $dispatch();
    Telescope::store(app(EntriesRepository::class));
}

function queryRow(array $overrides): array
{
    return $overrides + [
        'app' => '', 'environment' => 'testing', 'connection' => 'testing', 'bucket' => now()->startOfHour()->toDateTimeString(),
        'executions' => 10, 'runs' => 10, 'n_plus_one' => 0, 'total_us' => 1_000_000, 'max_ms' => 100, 'h2' => 10,
    ];
}

it('keeps the rollup\'s own writes out of the job\'s run, and the queue\'s own statements off the Queries page', function () {
    deployedQueue(fn () => ChildJob::dispatch()->onConnection('database'));
    workUntilEmpty();

    $run     = storedJob(ChildJob::class)->content['updated_batch_id'];
    $entries = storedEntries('query')->where('batch_id', $run)->pluck('content.sql')->implode("\n");

    expect($entries)->toContain('child work')->not->toContain('telescope_lens_')
        // The worker deleted the job from the `jobs` table inside the attempt: its statement, not the job's.
        ->and(collect($this->getJson('/telescope-lens/queries')->json('queries'))->pluck('sql')->all())->toBe(['select ?']);
});

it('leaves out only the worker\'s statements: a table named like the queue\'s still counts, and so does `jobs` on another driver', function () {
    $recorder = app(PerformanceRecorder::class);
    $recorder->jobStarted('database');
    $recorder->query('delete from "jobs" where "id" = ?', 2.0, 'testing');
    $recorder->query('insert into "failed_jobs" ("uuid", "payload") values (?, ?)', 2.0, 'testing');
    $recorder->query('update "job_batches" set "pending_jobs" = ? where "id" = ?', 2.0, 'testing');
    $recorder->query('select * from "jobs_report" where "id" = ?', 2.0, 'testing');
    $recorder->flushWork();
    $recorder->jobStarted('redis');
    $recorder->query('select * from "jobs" where "id" = ?', 2.0, 'testing');
    $recorder->flushWork();

    expect(collect($this->getJson('/telescope-lens/queries')->json('queries'))->pluck('sql')->sort()->values()->all())
        ->toBe(['select * from "jobs" where "id" = ?', 'select * from "jobs_report" where "id" = ?']);
});

it('adds up the time of queries that take less than a millisecond', function () {
    $recorder = app(PerformanceRecorder::class);
    foreach (range(1, 1000) as $run) {
        $recorder->query('select * from settings where key = ?', 0.4, 'testing');
        $recorder->flushWork();
    }

    $query = $this->getJson('/telescope-lens/queries')->json();

    expect($query['queries'][0])->toMatchArray(['executions' => 1000, 'avg_ms' => 0.4])
        ->and($query['queries'][0]['total_ms'])->toEqual(400)
        ->and($query['summary']['total_ms'])->toEqual(400);
});

it('counts one pattern for statements that differ only in a value written into the SQL, and keeps no value', function () {
    $recorder = app(PerformanceRecorder::class);
    foreach (['ana@example.com', 'ben@example.com', 'cy@example.com'] as $email) {
        $recorder->query("select * from users where email = '{$email}'", 2.0, 'testing');
    }
    $recorder->flushWork();

    $stored = DB::connection('testing')->table('telescope_lens_queries')->get();

    expect($stored)->toHaveCount(1)
        ->and($stored[0]->sql)->toBe('select * from users where email = ?')
        ->and((int) $stored[0]->executions)->toBe(3)
        ->and((int) $stored[0]->runs)->toBe(1);
});

it('stops adding new patterns to an hour past its cap, and still counts the ones it has', function () {
    $rollup = app(HourlyRollup::class);
    $add    = fn (string $hash) => $rollup->add('telescope_lens_queries',
        ['app' => '', 'environment' => 'testing', 'hash' => sha1($hash), 'bucket' => now()->startOfHour()->toDateTimeString()],
        ['executions' => 1, 'runs' => 1], ['max_ms' => 5], ['connection' => 'testing', 'sql' => $hash], 2);

    foreach (['a', 'b', 'c', 'a', 'c'] as $hash) {
        $add($hash);
    }

    expect(DB::connection('testing')->table('telescope_lens_queries')->orderBy('id')->pluck('executions', 'sql')->all())->toEqual(['a' => 2, 'b' => 1])
        ->and(WorkRollup::MAX_NEW_PER_HOUR)->toBeGreaterThan(WorkRollup::MAX_ROWS);
});

it('counts a pattern as run as an N+1 only when a select ran that often, as the N+1 issue does', function () {
    config(['telescope-lens.performance.n_plus_one_threshold' => 5]);
    $recorder = app(PerformanceRecorder::class);
    foreach (range(1, 8) as $row) {
        $recorder->query('insert into audit_log (line) values (?)', 1.0, 'testing');
        $recorder->query('select * from line_items where order_id = ?', 1.0, 'testing');
    }
    $recorder->flushWork();

    expect(collect($this->getJson('/telescope-lens/queries')->json('queries'))->pluck('n_plus_one', 'sql')->all())->toBe([
        'insert into audit_log (line) values (?)'      => 0,
        'select * from line_items where order_id = ?' => 1,
    ]);
});

it('lists the first patterns of the order asked for, and says how many there are', function () {
    $rows = array_map(fn (int $i) => queryRow(['hash' => sha1("q{$i}"), 'sql' => "select * from t{$i}"]), range(1, 120));
    $rows[] = queryRow(['hash' => sha1('n+1'), 'sql' => 'select * from line_items where order_id = ?',
        'executions' => 90000, 'runs' => 300, 'n_plus_one' => 300, 'total_us' => 40_000, 'max_ms' => 30000, 'h2' => 0, 'h0' => 90000]);
    foreach (array_chunk($rows, 40) as $chunk) {
        DB::connection('testing')->table('telescope_lens_queries')->insert(array_map(fn ($row) => $row + ['h0' => 0, 'h2' => 0], $chunk));
    }

    $byTime = $this->getJson('/telescope-lens/queries')->json();
    $byN1   = $this->getJson('/telescope-lens/queries?sort=n_plus_one')->json();
    $least  = $this->getJson('/telescope-lens/queries?sort=total_ms&dir=asc')->json();

    // The pattern that costs least in total is the worst N+1 and the slowest: each order has its own first 100.
    expect($byTime)->toMatchArray(['sort' => 'total_ms', 'direction' => 'desc'])
        ->and($byTime['summary']['patterns'])->toBe(121)
        ->and($byTime['queries'])->toHaveCount(100)
        ->and(array_column($byTime['queries'], 'sql'))->not->toContain('select * from line_items where order_id = ?')
        ->and($byN1['queries'][0]['sql'])->toBe('select * from line_items where order_id = ?')
        ->and($least)->toMatchArray(['sort' => 'total_ms', 'direction' => 'asc'])
        ->and($least['queries'][0]['sql'])->toBe('select * from line_items where order_id = ?');
});

it('keeps no webhook URL in the alert history, in the page or in the log', function () {
    config(['telescope-lens.alerts.channels' => [
        'ops'   => ['type' => 'slack', 'webhook_url' => 'http://127.0.0.1:1/services/T000/B000/SECRETTOKEN'],
        'pager' => ['type' => 'webhook', 'url' => 'http://user:hunter2@127.0.0.1:1/hook?key=QUERYSECRET'],
    ]]);
    $logged = [];
    app('log')->listen(function ($message) use (&$logged) {
        $logged[] = $message->message . ' ' . json_encode($message->context);
    });
    $issue = lensIssue(['message' => 'Card was declined']);

    app(AlertSender::class)->send($issue, 'new');
    app(AlertSender::class)->notice(['event' => 'app.silent', 'headline' => 'billing went silent', 'text' => 'No events for 2 hours']);

    $kept = DB::connection('testing')->table('telescope_lens_alerts_sent')->pluck('error')->implode("\n")
        . json_encode($this->getJson('/telescope-lens/alerts')->json())
        . json_encode($this->getJson('/telescope-lens/overview')->json())
        . implode("\n", $logged);

    expect(DB::connection('testing')->table('telescope_lens_alerts_sent')->where('delivered', false)->count())->toBe(4)
        ->and($kept)->toContain('http://127.0.0.1:1')   // which host did not answer is still said
        ->not->toContain('SECRETTOKEN')->not->toContain('hunter2')->not->toContain('QUERYSECRET')->not->toContain('/services/');
});

it('leaves the application\'s transaction usable when an alert is sent in it and the history table is not migrated', function () {
    Schema::connection('testing')->drop('telescope_lens_alerts_sent');
    config(['telescope-lens.alerts.channels' => ['ops' => ['type' => 'slack', 'webhook_url' => 'https://hooks.slack.test/ok']]]);
    Http::fake(['hooks.slack.test/*' => Http::response('ok')]);

    // On PostgreSQL a failed statement aborts the transaction it runs in: the next query would fail.
    $count = DB::connection('testing')->transaction(function () {
        app(AlertSender::class)->notice(['event' => 'app.silent', 'headline' => 'billing went silent', 'text' => 'x']);

        return DB::connection('testing')->table('telescope_entries')->count();
    });

    expect($count)->toBeInt();
    Http::assertSentCount(1);
});

it('leaves the application\'s transaction usable when a request\'s numbers cannot be written', function () {
    Schema::connection('testing')->drop('telescope_lens_queries');
    $recorder = app(PerformanceRecorder::class);

    $count = DB::connection('testing')->transaction(function () use ($recorder) {
        $recorder->query('select * from orders where id = ?', 2.0, 'testing');
        $recorder->flushWork();

        return DB::connection('testing')->table('telescope_entries')->count();
    });

    expect($count)->toBeInt();
});

it('answers a parameter sent as a list like one it does not know, not with an error', function (string $url, int $status) {
    $this->getJson('/telescope-lens' . $url)->assertStatus($status);
})->with([
    'jobs sort'        => ['/jobs?sort[]=x&hours[]=1&environment[]=x', 200],
    'job runs name'    => ['/jobs/runs?name[]=x', 422],
    'job runs filters' => ['/jobs/runs?name=App%5CJobs%5CX&connection[]=x&queue[]=x&outcome[]=failed&limit[]=1', 200],
    'http sort'        => ['/http?sort[]=x&environment[]=x', 200],
    'queries sort'     => ['/queries?sort[]=x&dir[]=asc', 200],
    'release version'  => ['/releases/issues?version[]=x', 422],
    'release app'      => ['/releases/issues?version=1.0&app[]=x&environment[]=x', 200],
    'alerts filters'   => ['/alerts?channel[]=x&delivered[]=0&hours[]=1', 200],
    'overview hours'   => ['/overview?hours[]=1', 200],
]);

it('leaves Lens\'s own jobs\' outgoing calls out of the application\'s, and untagged', function () {
    Http::fake(['vectors.test/*' => Http::response('ok'), 'api.stripe.test/*' => Http::response('ok')]);
    Route::get('/pay', function () {
        Http::get('https://api.stripe.test/charges');
        PerformanceRecorder::outside(fn () => Http::get('https://vectors.test/collections'));

        return 'ok';
    });

    $this->get('/pay')->assertOk();
    app()->terminate();

    $calls = storedEntries('client_request')->keyBy(fn ($call) => parse_url($call->content['uri'], PHP_URL_HOST));

    expect(collect($this->getJson('/telescope-lens/http')->json('hosts'))->pluck('host')->all())->toBe(['api.stripe.test'])
        ->and(tagsOf($calls['api.stripe.test']->uuid))->toContain('host:api.stripe.test')
        ->and(tagsOf($calls['vectors.test']->uuid))->not->toContain('host:vectors.test')
        ->and(PerformanceRecorder::paused())->toBeFalse();
});

it('reads each rollup once for the Overview, and only counts for the nav', function () {
    deployedQueue(fn () => FailingJob::dispatch()->onConnection('database'));
    workUntilEmpty();
    Route::get('/slow', fn () => 'ok');
    $this->get('/slow')->assertOk();
    app()->terminate();

    $read = function (Closure $work): array {
        DB::connection('testing')->flushQueryLog();
        DB::connection('testing')->enableQueryLog();
        $result = $work();
        DB::connection('testing')->disableQueryLog();

        return [$result, collect(DB::connection('testing')->getQueryLog())->pluck('query')];
    };
    $reads = fn ($queries, string $table) => $queries->filter(fn ($sql) => preg_match('/from "?`?' . $table . '\b/', $sql) === 1)->count();

    [$overview, $queries] = $read(fn () => app(OverviewReport::class)->build(24));
    [$badges, $counted]   = $read(fn () => app(OverviewReport::class)->badges());

    expect($overview['attention'])->toHaveKey('failing_jobs')
        ->and($overview['health'])->toMatchArray(['requests' => 1, 'job_attempts' => 1])
        ->and($reads($queries, 'telescope_lens_perf'))->toBe(1)
        ->and($reads($queries, 'telescope_lens_jobs'))->toBe(1)
        ->and($badges)->toBe(['jobs' => 1, 'alerts' => 0])
        ->and($counted)->toHaveCount(2)
        // The nav's count asks for three columns of the failing rows, not every row's histogram.
        ->and($counted->implode(' '))->not->toContain('select *');
});
