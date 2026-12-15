<?php

use DevSarto\TelescopeLens\Events\IssueAlertRaised;
use DevSarto\TelescopeLens\Jobs\IndexBatchJob;
use DevSarto\TelescopeLens\Jobs\SendAlertNoticeJob;
use DevSarto\TelescopeLens\Jobs\SendIssueAlertJob;
use DevSarto\TelescopeLens\Listeners\TelescopeListener;
use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use DevSarto\TelescopeLens\Services\Issues\IssueFingerprinter;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\Issues\IssueRepository;
use DevSarto\TelescopeLens\Services\SourceMapResolver;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

/**
 * One test per finding of the strict review (the A-numbers are the plan's).
 */

/** Writes PHP source into a fake release directory and returns its absolute path. */
function reviewSource(string $relative, string $source, string $release = 'r1'): string
{
    $path = sys_get_temp_dir() . '/telescope-lens-tests/review/' . $release . '/' . $relative;
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $source);

    return $path;
}

// ─── A1 ──────────────────────────────────────────────────────────────────────

it('masks secrets and personal data in alert text', function () {
    $issue = lensIssue([
        'message' => 'SQLSTATE[23000]: duplicate (SQL: insert into users (email, token) values (jane@acme.test, token=abc123456789))',
        'culprit' => 'POST /invite?token=s3cr3t-value',
    ]);

    $payload = app(AlertSender::class)->payload($issue, 'new');

    expect($payload['issue']['message'])->not->toContain('jane@acme.test')->toContain('[email]');
    expect($payload['issue']['message'])->not->toContain('abc123456789');
    expect($payload['issue']['culprit'])->not->toContain('s3cr3t-value');
});

it('leaves alert text alone when redact_alerts is off', function () {
    config()->set('telescope-lens.privacy.redact_alerts', false);
    $issue = lensIssue(['message' => 'No account for jane@acme.test']);

    expect(app(AlertSender::class)->payload($issue, 'new')['issue']['message'])->toContain('jane@acme.test');
});

it('masks alert text even when LLM redaction is switched off', function () {
    config()->set('telescope-lens.privacy.redact', false);
    $issue = lensIssue(['message' => 'No account for jane@acme.test']);

    expect(app(AlertSender::class)->payload($issue, 'new')['issue']['message'])->not->toContain('jane@acme.test');
});

// ─── A2 ──────────────────────────────────────────────────────────────────────

it('does not name a closure after its parameter or return type', function () {
    $file = reviewSource('app/Services/Importer.php', <<<'PHP'
<?php

namespace App\Services;

class Importer
{
    public function run(array $rows): array
    {
        return array_map(function (Row $row): int {
            throw new \RuntimeException('bad row');
        }, $rows);
    }
}
PHP);

    $frame = app(IssueFingerprinter::class)->fingerprint([
        'class' => 'RuntimeException', 'file' => $file, 'line' => 10, 'trace' => [],
    ])['frames'][0];

    expect($frame['symbol'])->toBe('App\\Services\\Importer@run');
});

it('is not thrown off by "{$var}" inside a string', function () {
    $file = reviewSource('app/Services/Permits.php', <<<'PHP'
<?php

namespace App\Services;

class Permits
{
    public function issue(int $id): void
    {
        $label = "Permit #{$id}";
        $other = "${id}";

        throw new \RuntimeException($label);
    }

    public function revoke(int $id): void
    {
        throw new \RuntimeException('cannot revoke');
    }
}
PHP);

    $map = collect(app(SourceMapResolver::class)->resolve($file))->where('kind', 'function')->keyBy('name');

    expect($map['issue']['start'])->toBe(7);
    expect($map['issue']['end'])->toBe(13);
    expect($map['revoke']['start'])->toBe(15);

    $frame = app(IssueFingerprinter::class)->fingerprint([
        'class' => 'RuntimeException', 'file' => $file, 'line' => 17, 'trace' => [],
    ])['frames'][0];
    expect($frame['symbol'])->toBe('App\\Services\\Permits@revoke');
});

// ─── A3 ──────────────────────────────────────────────────────────────────────

it('keeps two route closures of the same file apart', function () {
    $file = reviewSource('routes/web.php', <<<'PHP'
<?php

Route::get('/a', function () {
    throw new RuntimeException('a');
});

Route::get('/b', function (int $id) {
    throw new RuntimeException('b');
});
PHP);

    $fingerprinter = app(IssueFingerprinter::class);
    $a = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => $file, 'line' => 4, 'trace' => []]);
    $b = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => $file, 'line' => 8, 'trace' => []]);

    expect($a['frames'][0]['symbol'])->toBeNull();
    expect($a['hash'])->not->toBe($b['hash']);
    expect($a['frames'][0])->not->toHaveKey('_key');
});

// ─── A4 ──────────────────────────────────────────────────────────────────────

it('takes the route from the live request when Telescope kept only the exception', function () {
    Bus::fake();
    Route::get('/orders/{id}', fn () => ['recorded' => app(IssueRecorder::class)->record([lensException()])])->name('orders.show');

    // Test runs are console processes; this one has to look like a web request.
    $flag = new ReflectionProperty(app(), 'isRunningInConsole');
    $flag->setValue(app(), false);

    try {
        $this->get('/orders/42')->assertOk();
    } finally {
        $flag->setValue(app(), true);
    }

    $issue = lensIssues()->first();
    expect($issue->culprit)->toBe('GET /orders/42');
    expect(json_decode($issue->sample, true)['request']['uri'])->toBe('/orders/42');
});

it('takes the command name from the running artisan command', function () {
    Bus::fake();
    $argv = $_SERVER['argv'] ?? [];
    $_SERVER['argv'] = ['artisan', 'orders:sync', '--force'];

    try {
        app(IssueRecorder::class)->record([lensException()]);
    } finally {
        $_SERVER['argv'] = $argv;
    }

    expect(lensIssues()->value('culprit'))->toBe('artisan orders:sync');
});

it('prefers the batch entry over the live process when both exist', function () {
    Bus::fake();
    $batch = (string) Illuminate\Support\Str::uuid();

    app(IssueRecorder::class)->record([
        lensEntry('job', ['name' => 'App\\Jobs\\SendInvoice'], $batch),
        lensException([], $batch),
    ]);

    expect(lensIssues()->value('culprit'))->toBe('App\\Jobs\\SendInvoice');
});

// ─── A5 ──────────────────────────────────────────────────────────────────────

it('does not call a manual reopen a regression', function () {
    Bus::fake();
    $recorder = app(IssueRecorder::class);
    $issues   = app(IssueRepository::class);

    $recorder->record([lensException()]);
    $id = (int) lensIssues()->value('id');

    $issues->setStatus($id, 'resolved');
    $recorder->record([lensException()]);                     // comes back: a real regression
    expect($issues->find($id)['is_regression'])->toBeTrue();

    $issues->setStatus($id, 'resolved');
    $reopened = $issues->setStatus($id, 'unresolved');        // someone reopens it by hand

    expect($reopened['is_regression'])->toBeFalse();
    expect((int) lensIssues()->value('regressions'))->toBe(1); // the history is kept
});

// ─── A6 + A22 ────────────────────────────────────────────────────────────────

it('searches issues without regard to case, and counts what the search matches', function () {
    lensIssue(['exception_class' => 'App\\Exceptions\\PaymentFailed', 'message' => 'Card was DECLINED']);
    lensIssue(['exception_class' => 'RuntimeException', 'message' => 'timeout', 'status' => 'resolved']);
    lensIssue(['exception_class' => 'LogicException', 'message' => 'other']);

    $list = app(IssueRepository::class)->list(['q' => 'pAyMeNtFaIlEd', 'status' => 'all']);
    expect($list['total'])->toBe(1);
    expect($list['counts'])->toBe(['unresolved' => 1, 'resolved' => 0, 'ignored' => 0]);

    expect(app(IssueRepository::class)->list(['q' => 'declined'])['total'])->toBe(1);

    // Without a search the tabs count everything.
    expect(app(IssueRepository::class)->list([])['counts'])->toBe(['unresolved' => 2, 'resolved' => 1, 'ignored' => 0]);
});

// ─── A7 ──────────────────────────────────────────────────────────────────────

it('still sends the alert when an application listener throws', function () {
    Bus::fake();
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/abc');
    Event::listen(IssueAlertRaised::class, fn () => throw new RuntimeException('listener bug'));

    app(IssueRecorder::class)->record([lensException()]);

    Bus::assertDispatchedTimes(SendIssueAlertJob::class, 1);
});

// ─── A8 ──────────────────────────────────────────────────────────────────────

it('says once that the hourly alert limit was reached', function () {
    Bus::fake();
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/abc');
    config()->set('telescope-lens.alerts.max_per_hour', 2);

    foreach (range(1, 6) as $i) {
        app(IssueRecorder::class)->record([lensException(['class' => "App\\Exceptions\\Broken{$i}"])]);
    }

    Bus::assertDispatchedTimes(SendIssueAlertJob::class, 2);
    Bus::assertDispatchedTimes(SendAlertNoticeJob::class, 1);
    Bus::assertDispatched(SendAlertNoticeJob::class, fn ($job) => $job->notice['event'] === 'alerts.capped'
        && str_contains($job->notice['headline'], '2 per hour'));
});

it('delivers a notice to every configured channel', function () {
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/abc');
    config()->set('telescope-lens.alerts.webhook.url', 'https://ops.test/hook');
    config()->set('telescope-lens.alerts.mail.to', ['oncall@acme.test']);
    Illuminate\Support\Facades\Http::fake(['*' => Illuminate\Support\Facades\Http::response('ok')]);
    Illuminate\Support\Facades\Mail::fake();

    $results = app(AlertSender::class)->notice([
        'event' => 'alerts.capped', 'headline' => 'Alert limit reached (2 per hour)', 'text' => 'More issues are being recorded.',
    ]);

    expect($results)->toBe(['mail' => true, 'slack' => true, 'webhook' => true]);
    Illuminate\Support\Facades\Http::assertSent(fn ($request) => $request->url() === 'https://ops.test/hook'
        && $request['event'] === 'alerts.capped');
    Illuminate\Support\Facades\Http::assertSent(fn ($request) => str_contains($request->url(), 'hooks.slack.test')
        && str_contains($request['text'], 'Alert limit reached'));
});

// ─── A9 ──────────────────────────────────────────────────────────────────────

it('does not stamp replayed history with the release that is deployed today', function () {
    config()->set('telescope-lens.release', 'v9.9.9');

    app(IssueRecorder::class)->record([lensException([], null, '2026-01-01 10:00:00')], alert: false, backfill: true);

    $issue = lensIssues()->first();
    expect($issue->first_release)->toBeNull();
    expect($issue->last_release)->toBeNull();
});

// ─── A10 ─────────────────────────────────────────────────────────────────────

it('only treats the dashboard prefix as its own when it is a whole path segment', function () {
    Bus::fake();
    config()->set('telescope-lens.route.prefix', 'lens');
    $listener = app(TelescopeListener::class);

    $listener->handle([lensEntry('request', ['uri' => '/api/lenses/5', 'method' => 'GET'], 'batch-app')]);
    Bus::assertDispatchedTimes(IndexBatchJob::class, 1);

    $listener->handle([lensEntry('request', ['uri' => '/lens/issues?status=all', 'method' => 'GET'], 'batch-own')]);
    $listener->handle([lensEntry('request', ['uri' => '/lens', 'method' => 'GET'], 'batch-own-2')]);
    Bus::assertDispatchedTimes(IndexBatchJob::class, 1);
});

// ─── A11 + A21 ───────────────────────────────────────────────────────────────

it('returns analysis and chart times in one unambiguous format', function () {
    $issue = lensIssue(['ai_analysis' => '**Root cause**: x', 'ai_analysed_at' => '2026-03-01 09:30:00']);

    $cached = app(DevSarto\TelescopeLens\Services\Issues\IssueAnalysisService::class)->analyse((int) $issue->id);
    $detail = app(IssueRepository::class)->find((int) $issue->id);

    expect($cached['analysed_at'])->toMatch('/^2026-03-01T09:30:00[+-]\d{2}:\d{2}$/');
    expect($cached['analysed_at'])->toBe($detail['ai_analysed_at']);
    expect($detail['hourly_from'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:00:00[+-]\d{2}:\d{2}$/');
});

// ─── A13 ─────────────────────────────────────────────────────────────────────

it('groups an error in a Blade view across release directories', function () {
    $fingerprinter = app(IssueFingerprinter::class);

    $error = fn (string $release, string $hash) => [
        'class'   => 'Illuminate\\View\\ViewException',
        'message' => "Undefined variable \$order (View: /var/www/releases/{$release}/resources/views/orders/show.blade.php)",
        'file'    => "/var/www/releases/{$release}/storage/framework/views/{$hash}.php",
        'line'    => 12,
        'trace'   => [
            ['file' => "/var/www/releases/{$release}/vendor/laravel/framework/src/Illuminate/View/Engines/PhpEngine.php", 'line' => 58],
        ],
    ];

    $a = $fingerprinter->fingerprint($error('20260101', 'a1b2c3'));
    $b = $fingerprinter->fingerprint($error('20260215', 'ffee99'));
    $other = $fingerprinter->fingerprint(array_merge($error('20260101', 'a1b2c3'), [
        'message' => 'Undefined variable $user (View: /var/www/releases/20260101/resources/views/users/show.blade.php)',
    ]));

    expect($a['hash'])->toBe($b['hash']);
    expect($a['hash'])->not->toBe($other['hash']);
});

// ─── A23 ─────────────────────────────────────────────────────────────────────

it('sees a burst that straddles the top of the hour', function () {
    $issue = lensIssue();
    $stats = DB::connection('testing')->table('telescope_lens_issue_stats');
    $stats->insert(['issue_id' => $issue->id, 'bucket' => '2026-03-01 09:00:00', 'count' => 40]);
    $stats->insert(['issue_id' => $issue->id, 'bucket' => '2026-03-01 10:00:00', 'count' => 40]);

    $recorder = app(IssueRecorder::class);

    // 10:03 — almost all of the previous hour is still inside the last 60 minutes.
    expect($recorder->occurrencesInLastHour((int) $issue->id, '2026-03-01 10:03:00'))->toBe(78);
    // 10:57 — almost none of it is.
    expect($recorder->occurrencesInLastHour((int) $issue->id, '2026-03-01 10:57:00'))->toBe(42);
});

it('raises a spike alert for a burst split across two hours', function () {
    Bus::fake();
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/abc');
    config()->set('telescope-lens.alerts.spike.threshold', 50);
    config()->set('telescope-lens.alerts.on.new', false);

    Illuminate\Support\Carbon::setTestNow('2026-03-01 10:02:00');
    $recorder = app(IssueRecorder::class);
    $recorder->record([lensException([], null, '2026-03-01 10:02:00')]);
    $id = (int) lensIssues()->value('id');

    DB::connection('testing')->table('telescope_lens_issue_stats')
        ->insert(['issue_id' => $id, 'bucket' => '2026-03-01 09:00:00', 'count' => 45]);
    DB::connection('testing')->table('telescope_lens_issue_stats')
        ->where('issue_id', $id)->where('bucket', '2026-03-01 10:00:00')->update(['count' => 10]);

    $recorder->record([lensException([], null, '2026-03-01 10:02:30')]);
    Illuminate\Support\Carbon::setTestNow();

    Bus::assertDispatched(SendIssueAlertJob::class, fn ($job) => $job->reason === 'spike');
});
