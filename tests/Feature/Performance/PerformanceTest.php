<?php

use DevSarto\TelescopeLens\Jobs\SendAlertNoticeJob;
use DevSarto\TelescopeLens\Services\Performance\CronMonitor;
use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use DevSarto\TelescopeLens\Services\Performance\PerformanceReport;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Phase 7: performance rollups, performance issues, scheduled tasks.
 */

beforeEach(fn () => Bus::fake());

function perfRequest(int $ms, int $status = 200, ?string $route = '/orders/{order}', array $queries = []): void
{
    $recorder = app(PerformanceRecorder::class);
    foreach ($queries as [$sql, $time]) {
        $recorder->query($sql, $time);
    }
    $recorder->responded($status, 'GET', $route, microtime(true) - $ms / 1000);
    $recorder->flush();
}

it('rolls requests up per route with percentiles and error rate', function () {
    config()->set('telescope-lens.performance.slow_request_ms', 0);

    foreach (range(1, 90) as $i) {
        perfRequest(40);
    }
    foreach (range(1, 9) as $i) {
        perfRequest(450, 200);
    }
    perfRequest(2500, 500);
    perfRequest(30, 200, '/health');

    $routes = collect(app(PerformanceReport::class)->routes(24))->keyBy('route');
    $orders = $routes['/orders/{order}'];

    expect($orders['count'])->toBe(100);
    expect($orders['error_rate'])->toBe(1.0);
    expect($orders['p50'])->toBeLessThanOrEqual(50);
    expect($orders['p95'])->toBeGreaterThan(300)->toBeLessThanOrEqual(500);
    expect($orders['p99'])->toBeGreaterThan(400);
    expect($orders['max_ms'])->toBeGreaterThanOrEqual(2500);
    expect($routes['/health']['count'])->toBe(1);
    expect(array_key_first($routes->all()))->toBe('/orders/{order}');      // sorted by p95
});

it('totals the whole application from the same rows, with the routes\' histograms added together', function () {
    config()->set('telescope-lens.performance.slow_request_ms', 0);

    // Uneven on purpose: a busy fast route and a rare slow one. The median of all requests is fast;
    // an average of the two routes' medians, weighted or not, would not be.
    foreach (range(1, 90) as $i) {
        perfRequest(40, 200, '/fast', [['select 1', 1.5], ['select 2', 2.5]]);
    }
    foreach (range(1, 7) as $i) {
        perfRequest(2500, 200, '/slow');
    }
    foreach (range(1, 3) as $i) {
        perfRequest(2600, 500, '/slow');
    }

    $overview = app(PerformanceReport::class)->overview(24);
    $summary  = $overview['summary'];

    expect($summary['count'])->toBe(100)
        ->and($summary['errors'])->toBe(3)
        ->and($summary['error_rate'])->toBe(3.0)
        ->and($summary['queries'])->toBe(180)
        ->and($summary['queries_per_request'])->toBe(1.8)
        ->and($summary['routes'])->toBe(2)
        ->and($summary['rpm'])->toBe(round(100 / (24 * 60), 2))
        ->and($summary['p50'])->toBeLessThanOrEqual(50)
        ->and($summary['p95'])->toBeGreaterThan(2000)
        ->and($summary['max_ms'])->toBeGreaterThanOrEqual(2600);

    // Exactly the rows the routes are made of
    expect(array_sum(array_column($overview['routes'], 'count')))->toBe($summary['count']);
});

it('keeps routes() as it was, and reads the rollups once for routes and totals', function () {
    config()->set('telescope-lens.performance.slow_request_ms', 0);
    perfRequest(40, 200, '/a');
    perfRequest(900, 200, '/b');

    $report = app(PerformanceReport::class);
    $conn   = DB::connection('testing');
    $conn->enableQueryLog();
    $conn->flushQueryLog();
    $overview = $report->overview(24, 'count');
    $reads    = collect($conn->getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'telescope_lens_perf'))->count();
    $conn->disableQueryLog();

    expect($reads)->toBe(1)
        ->and($report->routes(24, 'count'))->toBe($overview['routes'])
        ->and(array_column($report->routes(24, 'p95'), 'route'))->toBe(['/b', '/a'], 'sorted by what was asked');
});

it('answers zero totals, not an error, when nothing was recorded', function () {
    $summary = app(PerformanceReport::class)->overview(24)['summary'];

    expect($summary)->toMatchArray(['count' => 0, 'errors' => 0, 'error_rate' => 0.0, 'p50' => 0, 'queries' => 0, 'queries_per_request' => 0.0, 'routes' => 0]);
});

it('sends the summary beside the routes, and changes nothing about them', function () {
    config()->set('telescope-lens.performance.slow_request_ms', 0);
    perfRequest(40, 200, '/a');

    $this->getJson('/telescope-lens/performance?hours=24&sort=count')
        ->assertOk()
        ->assertJsonPath('summary.count', 1)
        ->assertJsonPath('routes.0.route', '/a')
        ->assertJsonStructure(['enabled', 'hours', 'routes', 'summary', 'cron']);
});

it('skips requests no route matched, and counts sampled ones for the rest', function () {
    config()->set('telescope-lens.performance.slow_request_ms', 0);
    perfRequest(20, 404, null);
    expect(DB::connection('testing')->table('telescope_lens_perf')->count())->toBe(0);

    config()->set('telescope-lens.performance.sample_rate', 0.5);
    mt_srand(7);
    foreach (range(1, 200) as $i) {
        perfRequest(20);
    }
    $count = (int) DB::connection('testing')->table('telescope_lens_perf')->sum('count');
    expect($count)->toBeGreaterThan(140)->toBeLessThan(260);              // ~200, each sample counted twice
});

it('records slow requests, slow queries and N+1 queries as issues', function () {
    config()->set('telescope-lens.performance.slow_request_ms', 1000);
    config()->set('telescope-lens.performance.slow_query_ms', 500);
    config()->set('telescope-lens.performance.n_plus_one_threshold', 5);

    $queries = array_merge(
        array_fill(0, 7, ['select * from "authors" where "id" = ? limit 1', 2.0]),
        [['select * from "posts" where "id" in (?, ?, ?)', 1.0], ['select * from "posts" where "id" in (?, ?)', 1.0]],
        [['select count(*) from "orders" where "status" = ?', 800.0]],
    );

    perfRequest(1400, 200, '/posts', $queries);
    perfRequest(1600, 200, '/posts', $queries);       // the same problems again: same issues

    $issues = lensIssues()->orderBy('exception_class')->get()->keyBy('exception_class');
    expect($issues->keys()->all())->toBe(['perf.n_plus_one', 'perf.slow_query', 'perf.slow_request']);
    expect($issues->pluck('occurrences')->map(fn ($n) => (int) $n)->all())->toBe([2, 2, 2]);
    expect($issues['perf.n_plus_one']->message)->toContain('ran 7 times in GET /posts');
    expect($issues['perf.n_plus_one']->type)->toBe('performance');
    expect($issues['perf.n_plus_one']->level)->toBe('warning');
    // Where the query came from: this file, whatever the folder the package is checked out in is called.
    expect($issues['perf.n_plus_one']->file)->toEndWith('tests/Feature/Performance/PerformanceTest.php');

    $sample = json_decode($issues['perf.slow_request']->sample, true);
    expect($sample['context']['queries'])->toBe(10);
    expect($sample['context']['top_queries'][0]['sql'])->toContain('count(*)');
});

it('leaves fast, lean requests alone', function () {
    perfRequest(100, 200, '/fast', [['select 1', 1.0], ['select 2', 1.0]]);

    expect(lensIssues()->count())->toBe(0);
});

it('serves the numbers to the dashboard', function () {
    config()->set('telescope-lens.performance.enabled', true);
    config()->set('telescope-lens.performance.slow_request_ms', 0);
    perfRequest(120);

    $this->getJson('/telescope-lens/performance?hours=6')->assertOk()
        ->assertJsonPath('enabled', true)->assertJsonPath('hours', 6)
        ->assertJsonPath('routes.0.route', '/orders/{order}')->assertJsonPath('routes.0.count', 1);
});

it('estimates percentiles from the histogram without going past the slowest request', function () {
    $report = app(PerformanceReport::class);
    $h      = array_fill(0, 16, 0);
    $h[2]   = 100;                                  // all between 50 and 100 ms

    expect($report->percentile($h, 0.5, 80))->toBeLessThanOrEqual(80);
    expect($report->percentile($h, 0.99, 80))->toBe(80);
    expect($report->percentile(array_fill(0, 16, 0), 0.5, 0))->toBe(0);
});

// ─── Scheduled tasks ────────────────────────────────────────────────────────

function scheduled(string $command, string $expression = '* * * * *'): Illuminate\Console\Scheduling\Event
{
    $event = app(Schedule::class)->command($command);
    $event->expression = $expression;

    return $event;
}

it('tracks runs, failures and recovery of a scheduled task', function () {
    $monitor = app(CronMonitor::class);
    $task    = scheduled('reports:send');

    $monitor->starting($task);
    $monitor->finished($task, 1.25);

    $task->exitCode = 1;
    $monitor->finished($task, 0.5);
    $monitor->finished($task, 0.5);              // still failing: one notice only

    $task->exitCode = 0;
    $monitor->finished($task, 0.4);

    $row = collect($monitor->all())->firstWhere('label', 'artisan reports:send');
    expect($row)->toMatchArray(['state' => 'ok', 'runs' => 4, 'failures_in_row' => 0, 'last_duration_ms' => 400, 'last_status' => 'ok']);

    $events = collect(Bus::dispatched(SendAlertNoticeJob::class))->map(fn ($j) => $j->notice['event'])->all();
    expect($events)->toBe(['cron.failed', 'cron.recovered']);
});

it('notices a scheduled task that did not run', function () {
    $this->travelTo(now()->setTime(10, 0));
    $monitor = app(CronMonitor::class);
    $hourly  = scheduled('sync:prices', '0 * * * *');

    expect($monitor->checkMissed([$hourly]))->toBe([]);         // first sight: nothing to hold against it

    $this->travelTo(now()->setTime(11, 3));
    expect($monitor->checkMissed([$hourly]))->toBe([]);         // due at 11:00, still within the grace

    $this->travelTo(now()->setTime(11, 10));
    expect($monitor->checkMissed([$hourly]))->toBe(['artisan sync:prices']);
    expect($monitor->checkMissed([$hourly]))->toBe([]);         // said once

    Bus::assertDispatched(SendAlertNoticeJob::class, fn ($j) => $j->notice['event'] === 'cron.missed'
        && str_contains($j->notice['text'], 'schedule:run'));

    $monitor->starting($hourly);
    $monitor->finished($hourly, 2.0);
    expect(collect($monitor->all())->first()['state'])->toBe('ok');
});

it('does not hold a run against a task that started on time', function () {
    $this->travelTo(now()->setTime(9, 0));
    $monitor = app(CronMonitor::class);
    $task    = scheduled('cache:warm', '0 * * * *');
    $monitor->checkMissed([$task]);

    $this->travelTo(now()->setTime(10, 0, 30));
    $monitor->starting($task);
    $monitor->finished($task, 1.0);

    $this->travelTo(now()->setTime(10, 30));
    expect($monitor->checkMissed([$task]))->toBe([]);
});

it('routes scheduled-task notices by rule', function () {
    config()->set('telescope-lens.alerts.rules', [['name' => 'ops', 'when' => 'cron', 'channels' => ['oncall']]]);
    $task = scheduled('backup:run');
    $task->exitCode = 2;

    app(CronMonitor::class)->finished($task, 1.0);

    Bus::assertDispatched(SendAlertNoticeJob::class, fn ($j) => $j->channels === ['oncall'] && $j->notice['event'] === 'cron.failed');
});

// ─── Through real HTTP and the event wiring ────────────────────────────────

final class PerfProbeJob implements Illuminate\Contracts\Queue\ShouldQueue
{
    use Illuminate\Foundation\Bus\Dispatchable;

    public function handle(): void
    {
        DB::connection('testing')->select('select 42 as answer');
    }
}

it('times a real request through the wiring, including a job it runs on the sync queue', function () {
    config()->set('telescope-lens.performance.enabled', true);
    config()->set('telescope-lens.performance.n_plus_one_threshold', 5);
    config()->set('queue.default', 'sync');
    app(DevSarto\TelescopeLens\Services\Issues\Capture\CaptureRegistrar::class)->register();
    Bus::swap(app(Illuminate\Bus\Dispatcher::class));     // real dispatching for this test

    Illuminate\Support\Facades\Route::get('/probe/{id}', function () {
        foreach (range(1, 6) as $i) {
            DB::connection('testing')->select('select ? as n', [$i]);
        }
        PerfProbeJob::dispatch();                       // sync: runs here, used to wipe the timing

        return 'ok';
    });

    $this->get('/probe/1')->assertOk();
    app()->terminate();

    $row = DB::connection('testing')->table('telescope_lens_perf')->where('route', '/probe/{id}')->first();
    expect($row)->not->toBeNull();
    expect((int) $row->count)->toBe(1);
    expect((int) $row->queries)->toBe(7);
    expect(lensIssues()->where('exception_class', 'perf.n_plus_one')->exists())->toBeTrue();
});

it('does not time the dashboard or Telescope', function () {
    config()->set('telescope-lens.performance.enabled', true);
    app(DevSarto\TelescopeLens\Services\Issues\Capture\CaptureRegistrar::class)->register();

    $this->getJson('/telescope-lens/issues')->assertOk();
    app()->terminate();

    expect(DB::connection('testing')->table('telescope_lens_perf')->count())->toBe(0);
});

it('does not alert on performance issues unless a rule asks for them', function () {
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/x');
    config()->set('telescope-lens.performance.slow_request_ms', 100);

    perfRequest(500, 200, '/reports');
    Bus::assertNotDispatched(DevSarto\TelescopeLens\Jobs\SendIssueAlertJob::class);

    config()->set('telescope-lens.alerts.rules', [['name' => 'perf', 'when' => 'new', 'type' => 'performance']]);
    perfRequest(500, 200, '/exports');
    Bus::assertDispatched(DevSarto\TelescopeLens\Jobs\SendIssueAlertJob::class, fn ($j) => $j->rule === 'perf');
});

it('counts only repeated reads as N+1', function () {
    config()->set('telescope-lens.performance.n_plus_one_threshold', 5);
    perfRequest(50, 200, '/import', array_fill(0, 20, ['insert into "rows" ("v") values (?)', 0.5]));

    expect(lensIssues()->count())->toBe(0);
});

it('charts traffic and response time over time, for all routes or one', function () {
    config()->set('telescope-lens.performance.slow_request_ms', 0);
    foreach (range(1, 20) as $i) {
        perfRequest(40);
    }
    perfRequest(900, 500);
    perfRequest(30, 200, '/health');

    $all = $this->getJson('/telescope-lens/performance/series?hours=24')->assertOk()->json();
    expect($all['step_hours'])->toBe(1)->and(count($all['points']))->toBeGreaterThanOrEqual(24);
    $now = end($all['points']);
    expect($now['count'])->toBe(22)->and($now['errors'])->toBe(1)->and($now['p95'])->toBeGreaterThan(40);

    $one = $this->getJson('/telescope-lens/performance/series?hours=24&method=GET&route=/health')->json('points');
    expect(end($one)['count'])->toBe(1);

    // A week in three-hour steps keeps the chart readable.
    $week = $this->getJson('/telescope-lens/performance/series?hours=168')->json();
    expect($week['step_hours'])->toBe(3)->and(count($week['points']))->toBeLessThanOrEqual(57);
    expect(array_sum(array_column($week['points'], 'count')))->toBe(22);
});

it('keeps the last runs of each scheduled task for the dashboard', function () {
    $monitor = app(CronMonitor::class);
    $task    = scheduled('feeds:import');

    $monitor->finished($task, 1.5);
    $task->exitCode = 1;
    $monitor->finished($task, 0.25);

    $history = collect($monitor->all())->firstWhere('label', 'artisan feeds:import')['runs_history'];
    expect(array_column($history, 'status'))->toBe(['ok', 'failed'])
        ->and(array_column($history, 'duration_ms'))->toBe([1500, 250]);

    // Bounded: only the newest runs are kept.
    $task->exitCode = 0;
    foreach (range(1, CronMonitor::RUNS_KEPT + 5) as $i) {
        $monitor->finished($task, 0.1);
    }
    expect(DB::connection('testing')->table('telescope_lens_cron_runs')->count())->toBe(CronMonitor::RUNS_KEPT);
});

it('counts a non-zero scheduler exit once and still records later exceptions', function () {
    $task = scheduled('check:foreground');
    $monitor = app(CronMonitor::class);
    event(new Illuminate\Console\Events\ScheduledTaskStarting($task));
    $task->exitCode = 1;
    event(new Illuminate\Console\Events\ScheduledTaskFinished($task, 0.75));
    event(new Illuminate\Console\Events\ScheduledTaskFailed($task, new RuntimeException('exit 1')));

    $row = $monitor->all()[0];
    expect($row['runs'])->toBe(1)
        ->and($row['failures_in_row'])->toBe(1)
        ->and(array_column($row['runs_history'], 'duration_ms'))->toBe([750]);

    event(new Illuminate\Console\Events\ScheduledTaskStarting($task));
    event(new Illuminate\Console\Events\ScheduledTaskFailed($task, new RuntimeException('failed to start')));
    expect($monitor->all()[0]['runs'])->toBe(2);
});

it('waits for schedule:finish to record the background exit code', function () {
    // Starts are stored to the second: a clock that ticks past one mid-test would add a second.
    $this->freezeSecond();
    $task = scheduled('check:background')->runInBackground();
    $monitor = app(CronMonitor::class);
    event(new Illuminate\Console\Events\ScheduledTaskStarting($task));
    event(new Illuminate\Console\Events\ScheduledTaskFinished($task, 0.01));
    expect($monitor->all()[0]['runs'])->toBe(0);

    $this->travel(12)->seconds();
    $finished = scheduled('check:background')->runInBackground();
    $finished->exitCode = 1;
    event(new Illuminate\Console\Events\ScheduledBackgroundTaskFinished($finished));
    $row = $monitor->all()[0];
    expect($row['state'])->toBe('failing')
        ->and($row['runs'])->toBe(1)
        ->and($row['last_duration_ms'])->toBe(12000);
});

it('detects a stopped every-minute task even with five minutes of grace', function () {
    $this->travelTo(now()->setTime(8, 0));
    $monitor = app(CronMonitor::class);
    $task = scheduled('check:frequent');
    $monitor->starting($task);
    $this->travel(5)->minutes();
    expect($monitor->checkMissed([$task]))->toBe([]);
    $this->travel(1)->minute();
    expect($monitor->checkMissed([$task]))->toBe(['artisan check:frequent'])
        ->and($monitor->checkMissed([$task]))->toBe([]);
});

it('keeps the weekly chart and route totals aligned inside a partial first bucket', function () {
    $this->travelTo(now()->setTime(9, 30));
    perfRequest(100);
    $this->travel(2)->hours();
    perfRequest(200);
    $this->travel(167)->hours();

    $report = app(PerformanceReport::class);
    expect(array_sum(array_column($report->routes(168), 'count')))->toBe(1)
        ->and(array_sum(array_column($report->series(168)['points'], 'count')))->toBe(1);
});

it('advances hourly and grouped charts with immutable application dates', function () {
    Illuminate\Support\Facades\Date::use(Carbon\CarbonImmutable::class);
    try {
        perfRequest(200);
        $report = app(PerformanceReport::class);
        expect($report->series(24)['points'])->toHaveCount(24)
            ->and(array_sum(array_column($report->series(168)['points'], 'count')))->toBe(1);
    } finally {
        Illuminate\Support\Facades\Date::useDefault();
    }
});

it('honours a deliberate skip for that scheduled time only', function () {
    $this->travelTo(now()->setTime(8, 0));
    $monitor = app(CronMonitor::class);
    $task = scheduled('check:conditional', '0 * * * *');
    $monitor->checkMissed([$task]);
    $this->travel(1)->hour();
    event(new Illuminate\Console\Events\ScheduledTaskSkipped($task));
    $this->travel(6)->minutes();
    expect($monitor->checkMissed([$task]))->toBe([])
        ->and($monitor->all()[0]['last_started_at'])->toBeNull();
    $this->travel(1)->hour();
    expect($monitor->checkMissed([$task]))->toBe(['artisan check:conditional']);
});

it('omits ambiguous durations until all overlapping background runs have finished', function () {
    $monitor = app(CronMonitor::class);
    $task = scheduled('check:overlap')->runInBackground();
    $monitor->starting($task);
    $this->travel(60)->seconds();
    $monitor->starting($task);
    $this->travel(15)->seconds();
    $monitor->backgroundFinished($task);
    $task->exitCode = 1;
    $monitor->backgroundFinished($task);
    $row = $monitor->all()[0];
    expect($row['last_duration_ms'])->toBeNull()
        ->and(array_column($row['runs_history'], 'duration_ms'))->toBe([null, null])
        ->and(array_column($row['runs_history'], 'status'))->toBe(['ok', 'failed']);

    $task->exitCode = 0;
    $monitor->starting($task);
    $this->travel(4)->seconds();
    $monitor->backgroundFinished($task);
    expect($monitor->all()[0]['last_duration_ms'])->toBe(4000);
});

it('does not watch a task limited to other environments', function () {
    $this->travelTo(now()->setTime(10, 0));
    $monitor = app(CronMonitor::class);
    $prodOnly = scheduled('billing:charge', '0 * * * *')->environments('production');

    $monitor->checkMissed([$prodOnly]);
    $this->travelTo(now()->setTime(12, 30));

    expect($monitor->checkMissed([$prodOnly]))->toBe([])
        ->and($monitor->all())->toBe([]);
});

it('does not call a task missed while the app is down for maintenance', function () {
    $this->travelTo(now()->setTime(10, 0));
    $monitor = app(CronMonitor::class);
    $task    = scheduled('sync:prices', '0 * * * *');
    $monitor->checkMissed([$task]);

    $this->travelTo(now()->setTime(11, 30));
    app()->maintenanceMode()->activate([]);
    try {
        expect($monitor->checkMissed([$task]))->toBe([]);
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('keeps unnamed closure tasks on the same schedule apart', function () {
    $schedule = app(Schedule::class);
    $first    = $schedule->call(fn () => 'one')->hourly();
    $second   = $schedule->call(fn () => 'two')->hourly();

    $monitor = app(CronMonitor::class);
    $monitor->starting($first);
    $monitor->finished($first, 1.0);
    $second->exitCode = 1;
    $monitor->finished($second, 1.0);

    $rows = collect($monitor->all());
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('label')->every(fn ($l) => str_starts_with($l, 'Closure at tests/') || str_contains($l, 'PerformanceTest.php:')))->toBeTrue()
        ->and($rows->pluck('state')->sort()->values()->all())->toBe(['failing', 'ok']);
});

it('forgets a task a day after it leaves the schedule, with its runs', function () {
    $this->travelTo(now()->setTime(10, 0));
    $monitor = app(CronMonitor::class);
    $old     = scheduled('reports:send', '0 * * * *');
    $new     = scheduled('reports:send', '30 * * * *');   // the same command given a new time

    $monitor->checkMissed([$old]);
    $monitor->starting($old);
    $monitor->finished($old, 1.0);

    $this->travel(2)->hours();
    $monitor->checkMissed([$new]);
    expect($monitor->all())->toHaveCount(2);              // the old row stays for a while

    $this->travel(CronMonitor::FORGET_AFTER_HOURS)->hours();
    $monitor->checkMissed([]);                            // no schedule loaded: nothing is removed
    expect($monitor->all())->toHaveCount(2);

    $monitor->checkMissed([$new]);
    expect(collect($monitor->all())->pluck('expression')->all())->toBe(['30 * * * *'])
        ->and(DB::table('telescope_lens_cron_runs')->count())->toBe(0);
});
