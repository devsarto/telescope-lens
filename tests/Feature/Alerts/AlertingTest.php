<?php

use DevSarto\TelescopeLens\Jobs\SendAlertNoticeJob;
use DevSarto\TelescopeLens\Jobs\SendIssueAlertJob;
use DevSarto\TelescopeLens\Services\Alerts\AlertChannels;
use DevSarto\TelescopeLens\Services\Alerts\AlertDispatcher;
use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventBuilder;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;

/**
 * Phase 6: channels, rules, escalation, digest, trackers.
 */

beforeEach(function () {
    Bus::fake();
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/x');
    config()->set('telescope-lens.alerts.channels', [
        'oncall'  => ['type' => 'pagerduty', 'routing_key' => 'pd-key'],
        'teams'   => ['type' => 'teams', 'webhook_url' => 'https://teams.test/hook'],
        'discord' => ['type' => 'discord', 'webhook_url' => 'https://discord.test/hook'],
        'leads'   => ['type' => 'mail', 'to' => 'cto@acme.test, lead@acme.test'],
        'off'     => ['type' => 'slack', 'webhook_url' => null],
        'bogus'   => ['type' => 'carrier-pigeon', 'webhook_url' => 'x'],
    ]);
});

function alertEvent(string $key, array $overrides = []): array
{
    return $overrides + ['fingerprint' => sha1($key)] + app(EventBuilder::class)->fromThrowable(new RuntimeException($key));
}

it('knows its channels by name and skips the ones without a destination', function () {
    $channels = app(AlertChannels::class)->all();

    expect(array_keys($channels))->toBe(['slack', 'oncall', 'teams', 'discord', 'leads']);
    expect($channels['leads']['to'])->toBe(['cto@acme.test', 'lead@acme.test']);
});

it('formats Teams, Discord and PagerDuty messages and delivers to each', function () {
    Http::fake();
    $issue = lensIssue(['exception_class' => 'App\\Exceptions\\PaymentFailed', 'message' => 'Card @everyone declined', 'level' => 'fatal']);

    $results = app(AlertSender::class)->send(lensIssues()->where('id', $issue->id)->first(), 'new', ['teams', 'discord', 'oncall']);
    expect($results)->toBe(['oncall' => true, 'teams' => true, 'discord' => true]);

    Http::assertSent(fn ($r) => $r->url() === 'https://events.pagerduty.com/v2/enqueue'
        && $r['routing_key'] === 'pd-key'
        && $r['dedup_key'] === 'telescope-lens:' . config('app.name') . ':' . $issue->id
        && $r['payload']['severity'] === 'critical');
    Http::assertSent(fn ($r) => $r->url() === 'https://teams.test/hook'
        && $r['attachments'][0]['content']['type'] === 'AdaptiveCard'
        && $r['attachments'][0]['content']['actions'][0]['url'] === app(AlertSender::class)->issueUrl($issue->id));
    Http::assertSent(fn ($r) => $r->url() === 'https://discord.test/hook'
        && $r['allowed_mentions'] === ['parse' => []]
        && str_contains($r['embeds'][0]['description'], 'PaymentFailed'));
});

it('keeps the old behaviour when no rules are set', function () {
    app(IssueRecorder::class)->recordEvent(alertEvent('a'));

    Bus::assertDispatched(SendIssueAlertJob::class, fn ($job) => $job->reason === 'new' && $job->channels === null && $job->rule === null);
});

it('routes by rule, with filters, each rule once per issue', function () {
    config()->set('telescope-lens.alerts.rules', [
        ['name' => 'everything-new', 'when' => 'new', 'channels' => ['slack']],
        ['name' => 'payments', 'when' => 'new', 'class' => 'RuntimeException', 'tag' => ['tenant' => 'acme'], 'channels' => ['oncall']],
        ['name' => 'staging-only', 'when' => 'new', 'environment' => 'staging'],
    ]);
    $recorder = app(IssueRecorder::class);

    $recorder->recordEvent(alertEvent('pay', ['tags' => ['tenant' => 'acme']]));
    $recorder->recordEvent(alertEvent('pay', ['tags' => ['tenant' => 'acme']]));     // not new any more
    $recorder->recordEvent(alertEvent('other', ['tags' => ['tenant' => 'globex']]));

    $jobs = collect(Bus::dispatched(SendIssueAlertJob::class))->map(fn ($j) => [$j->issueId, $j->rule, $j->channels]);
    [$pay, $other] = lensIssues()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

    expect($jobs->all())->toBe([
        [$pay, 'everything-new', ['slack']],
        [$pay, 'payments', ['oncall']],
        [$other, 'everything-new', ['slack']],
    ]);
});

it('alerts once when an issue reaches a number of affected users', function () {
    config()->set('telescope-lens.alerts.rules', [['name' => 'wide', 'when' => 'users', 'threshold' => 3]]);
    $recorder = app(IssueRecorder::class);

    foreach (['u1', 'u2', 'u2', 'u3', 'u4'] as $i => $user) {
        $recorder->recordEvent(alertEvent('wide', ['id' => "e{$i}", 'user_key' => $user]));
    }

    // The rule looks at the issue before the occurrence is added, so it fires on the occurrence after the third user.
    Bus::assertDispatchedTimes(SendIssueAlertJob::class, 1);
    Bus::assertDispatched(SendIssueAlertJob::class, fn ($job) => $job->reason === 'users' && $job->rule === 'wide');
});

it('throttles spikes per rule', function () {
    config()->set('telescope-lens.alerts.rules', [['name' => 'busy', 'when' => 'spike', 'threshold' => 2, 'throttle_minutes' => 30]]);
    config()->set('telescope-lens.issues.detail_per_minute', 0);
    $recorder = app(IssueRecorder::class);

    foreach (range(1, 6) as $i) {
        $recorder->recordEvent(alertEvent('spiky'));
    }
    Bus::assertDispatchedTimes(SendIssueAlertJob::class, 1);

    $this->travel(31)->minutes();
    $recorder->recordEvent(alertEvent('spiky'));
    Bus::assertDispatchedTimes(SendIssueAlertJob::class, 2);
});

it('escalates an issue left unresolved, once per open spell', function () {
    config()->set('telescope-lens.alerts.rules', [['name' => 'escalate', 'when' => 'unresolved_for', 'hours' => 2, 'level' => 'error', 'channels' => ['oncall']]]);
    $old    = lensIssue(['first_seen_at' => now()->subHours(3)->toDateTimeString(), 'level' => 'error']);
    $young  = lensIssue(['first_seen_at' => now()->subHour()->toDateTimeString(), 'level' => 'error']);
    $quiet  = lensIssue(['first_seen_at' => now()->subHours(5)->toDateTimeString(), 'level' => 'warning']);
    $closed = lensIssue(['first_seen_at' => now()->subHours(5)->toDateTimeString(), 'status' => 'resolved']);

    $this->artisan('telescope-lens:alerts:evaluate')->expectsOutputToContain('Escalation alerts queued: 1')->assertSuccessful();
    $this->artisan('telescope-lens:alerts:evaluate')->expectsOutputToContain('Escalation alerts queued: 0');
    Bus::assertDispatched(SendIssueAlertJob::class, fn ($job) => $job->issueId === (int) $old->id && $job->reason === 'unresolved_for' && $job->channels === ['oncall']);

    // It comes back after being resolved: a new spell, a new escalation once it is old enough.
    $this->travel(10)->minutes();
    lensIssues()->where('id', $old->id)->update(['regressed_at' => now()->toDateTimeString()]);
    expect(app(AlertDispatcher::class)->evaluateScheduled())->toBe(0);
    $this->travel(3)->hours();
    expect(app(AlertDispatcher::class)->evaluateScheduled())->toBe(2);    // the regressed one and the one that was young
});

it('sends app silence only where a rule says, or everywhere without rules', function () {
    asMonitorForAlerts();
    $this->travel(-10)->minutes();
    app(\DevSarto\TelescopeLens\Services\Monitor\AppMonitor::class)->seen('shop', 'production');
    $this->travelBack();

    app(\DevSarto\TelescopeLens\Services\Monitor\AppMonitor::class)->check();
    Bus::assertDispatched(SendAlertNoticeJob::class, fn ($job) => $job->notice['event'] === 'app.silent' && $job->channels === null);

    config()->set('telescope-lens.alerts.rules', [['name' => 'dead', 'when' => 'app_silent', 'app' => 'billing', 'channels' => ['oncall']]]);
    expect(app(\DevSarto\TelescopeLens\Services\Alerts\AlertRules::class)->noticeChannels('app_silent', 'shop'))->toBe([]);
    expect(app(\DevSarto\TelescopeLens\Services\Alerts\AlertRules::class)->noticeChannels('app_silent', 'billing'))->toBe(['oncall']);
});

function asMonitorForAlerts(): void
{
    config()->set('telescope-lens.mode', 'monitor');
}

it('builds and sends a digest', function () {
    Http::fake();
    $loud = lensIssue(['exception_class' => 'App\\Exceptions\\Loud', 'message' => 'very loud']);
    DB::connection('testing')->table('telescope_lens_issue_stats')->insert(['issue_id' => $loud->id, 'bucket' => now()->startOfHour()->toDateTimeString(), 'count' => 40]);
    lensIssue(['regressed_at' => now()->subHour()->toDateTimeString()]);

    $this->artisan('telescope-lens:alerts:digest', ['--dry-run' => true])
        ->expectsOutputToContain('Daily digest — 2 new, 1 back')
        ->expectsOutputToContain("#{$loud->id} Loud — very loud (40×")
        ->assertSuccessful();

    config()->set('telescope-lens.alerts.digest.channels', ['discord']);
    $this->artisan('telescope-lens:alerts:digest')->assertSuccessful();
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r->url() === 'https://discord.test/hook' && str_contains($r['embeds'][0]['title'], 'Daily digest'));
});

it('opens a GitHub issue or a Jira ticket and links it', function () {
    config()->set('telescope-lens.integrations.github', ['token' => 'gh', 'repository' => 'acme/shop', 'labels' => ['bug'], 'api_url' => 'https://api.github.test']);
    config()->set('telescope-lens.integrations.jira', ['url' => 'https://acme.atlassian.test', 'email' => 'a@acme.test', 'token' => 't', 'project' => 'OPS', 'issue_type' => 'Bug', 'labels' => []]);
    Http::fake([
        'api.github.test/*'     => Http::response(['html_url' => 'https://github.test/acme/shop/issues/7'], 201),
        'acme.atlassian.test/*' => Http::response(['key' => 'OPS-12'], 201),
    ]);
    $issue = lensIssue(['message' => 'Mail to jane@example.com failed']);

    expect($this->getJson("/telescope-lens/issues/{$issue->id}")->json('trackers'))->toBe(['github', 'jira']);
    $this->postJson("/telescope-lens/issues/{$issue->id}/ticket", ['target' => 'trello'])->assertStatus(422);

    $this->postJson("/telescope-lens/issues/{$issue->id}/ticket", ['target' => 'github'])
        ->assertStatus(201)->assertJson(['url' => 'https://github.test/acme/shop/issues/7']);
    Http::assertSent(fn ($r) => $r->url() === 'https://api.github.test/repos/acme/shop/issues'
        && str_contains($r['title'], '[email]') && $r['labels'] === ['bug']);

    $this->postJson("/telescope-lens/issues/{$issue->id}/ticket", ['target' => 'jira'])
        ->assertStatus(201)->assertJson(['url' => 'https://acme.atlassian.test/browse/OPS-12']);
    Http::assertSent(fn ($r) => $r->url() === 'https://acme.atlassian.test/rest/api/3/issue' && $r['fields']['project']['key'] === 'OPS');

    $detail = $this->getJson("/telescope-lens/issues/{$issue->id}")->json();
    expect($detail['external_url'])->toBe('https://acme.atlassian.test/browse/OPS-12');
    expect(array_column($detail['activity'], 'action'))->toBe(['linked', 'linked']);
});

it('reports a tracker that refuses the ticket', function () {
    config()->set('telescope-lens.integrations.github', ['token' => 'gh', 'repository' => 'acme/shop', 'api_url' => 'https://api.github.test']);
    Http::fake(['api.github.test/*' => Http::response(['message' => 'Bad credentials'], 401)]);
    $issue = lensIssue();

    $this->postJson("/telescope-lens/issues/{$issue->id}/ticket", ['target' => 'github'])
        ->assertStatus(502)->assertJsonPath('error', 'GitHub refused the issue: HTTP 401 Bad credentials');
});
