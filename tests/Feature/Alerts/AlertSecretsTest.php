<?php

require_once __DIR__ . '/../Queue/WorkerHarness.php';

use DevSarto\TelescopeLens\Jobs\CreateTicketJob;
use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventFilter;
use DevSarto\TelescopeLens\Services\Performance\CronMonitor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;

/*
 * A webhook's URL and a routing key are secrets, and Telescope shows its entries to more people
 * than hold them. The text of a notice leaves the server like an issue's does.
 */

function storedAsText(): string
{
    Telescope::store(app(EntriesRepository::class));

    return DB::connection('testing')->table('telescope_entries')->pluck('content')->implode("\n");
}

it('does not record its own deliveries in Telescope', function () {
    bootRealQueue($this->app);
    config([
        'telescope-lens.alerts.slack.webhook_url' => 'https://hooks.slack.test/services/T0/B0/slacksecret',
        'telescope-lens.integrations.github.repo' => 'acme/shop',
        'telescope-lens.integrations.github.token' => 'ghtoken',
    ]);
    Http::fake(['*' => Http::response(['html_url' => 'https://github.com/acme/shop/issues/7', 'number' => 7], 201)]);
    Telescope::startRecording(false);
    $issue = lensIssue();

    app(AlertSender::class)->send($issue, 'new');
    app(AlertSender::class)->notice(['event' => 'cron.failed', 'headline' => 'Failed', 'text' => 'x']);
    CreateTicketJob::dispatchSync((int) $issue->id, 'github');
    Http::get('https://api.stripe.test/charges'); // the application's own is still recorded

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'slacksecret'));
    expect(storedAsText())->toContain('api.stripe.test')->not->toContain('slacksecret')->not->toContain('api.github.com');
    tearDownRealQueue();
});

it('masks secrets in a notice, unless told not to', function (bool $masks) {
    config(['telescope-lens.alerts.slack.webhook_url' => 'https://hooks.slack.test/x', 'telescope-lens.privacy.redact_alerts' => $masks]);
    Http::fake(['*' => Http::response('ok')]);

    app(AlertSender::class)->notice(['event' => 'cron.failed', 'headline' => 'Task failed for jane@example.com', 'text' => 'DB_PASSWORD=hunter2secret was refused']);

    Http::assertSent(fn (Request $request) => str_contains($request->body(), 'hunter2secret') !== $masks
        && str_contains($request->body(), 'jane@example.com') !== $masks);
})->with([true, false]);

it('stores a scheduled task\'s error masked where stored text is', function (bool $masks) {
    config(['telescope-lens.privacy.redact_stored' => $masks]);
    Http::fake();
    $task = app(Schedule::class)->command('import:run')->daily();

    app(CronMonitor::class)->failed($task, 'login failed: password=hunter2secret');

    $stored = json_encode([DB::connection('testing')->table('telescope_lens_cron_runs')->pluck('error'), DB::connection('testing')->table('telescope_lens_cron')->pluck('last_error')]);
    expect(str_contains($stored, 'login failed'))->toBeTrue()
        ->and(str_contains($stored, 'hunter2secret'))->toBe(! $masks);
})->with([true, false]);

it('masks an event\'s context by the name of its keys', function () {
    $event = app(EventFilter::class)->scrub(['context' => ['password' => 'plain words', 'order' => 5]], force: true);

    expect($event['context'])->toBe(['password' => '[redacted]', 'order' => 5]);
});
