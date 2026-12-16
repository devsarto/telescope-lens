<?php

use Illuminate\Support\Facades\Artisan;
use DevSarto\TelescopeLens\Services\Integrations\AutoTicketer;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventBuilder;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Automatic Jira bugs / GitHub issues, by severity. The queue is sync in tests, so the
 * job runs at once and the faked tracker sees the request.
 */

beforeEach(function () {
    Cache::flush();
    config()->set('telescope-lens.alerts.enabled', false);   // only the ticket traffic is of interest here
    config()->set('telescope-lens.integrations.jira', [
        'url' => 'https://acme.atlassian.test', 'email' => 'bot@acme.test', 'token' => 't', 'project' => 'OPS',
        'issue_type' => 'Bug', 'labels' => ['telescope-lens'], 'auto' => 'high', 'assignee' => 'acc-default', 'assign_from_dashboard' => true,
    ]);
    config()->set('telescope-lens.integrations.auto_environments', 'production');
    config()->set('telescope-lens.integrations.auto_max_per_hour', 10);

    Http::fake([
        'acme.atlassian.test/rest/api/3/user/search*' => Http::response([['accountId' => 'acc-maya']]),
        'acme.atlassian.test/rest/api/3/issue/*/comment' => Http::response(['id' => '1'], 201),
        'acme.atlassian.test/rest/api/3/issue' => Http::sequence()
            ->push(['key' => 'OPS-1'], 201)->push(['key' => 'OPS-2'], 201)->push(['key' => 'OPS-3'], 201),
    ]);
});

function ticketEvent(string $key, array $overrides = []): array
{
    return $overrides + ['fingerprint' => sha1($key), 'environment' => 'production']
        + app(EventBuilder::class)->fromThrowable(new RuntimeException($key), handled: false);
}

function jiraCreates(): array
{
    return Http::recorded(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/rest/api/3/issue'))->values()->all();
}

it('rates issues on the same scale as the setting', function () {
    $rate = fn (array $row) => AutoTicketer::severity((object) $row);

    expect($rate(['level' => 'fatal', 'type' => 'fatal', 'handled' => false]))->toBe('high')
        ->and($rate(['level' => 'critical', 'type' => 'log', 'handled' => true]))->toBe('high')
        ->and($rate(['level' => 'error', 'type' => 'exception', 'handled' => false]))->toBe('high')
        ->and($rate(['level' => 'error', 'type' => 'exception', 'handled' => true]))->toBe('medium')
        ->and($rate(['level' => 'error', 'type' => 'log', 'handled' => null]))->toBe('medium')
        ->and($rate(['level' => 'warning', 'type' => 'performance', 'handled' => null]))->toBe('low');

    expect(AutoTicketer::meets('medium', 'high'))->toBeFalse()
        ->and(AutoTicketer::meets('medium', 'medium'))->toBeTrue()
        ->and(AutoTicketer::meets('low', 'medium'))->toBeFalse()
        ->and(AutoTicketer::meets('low', 'all'))->toBeTrue()
        ->and(AutoTicketer::meets('high', 'off'))->toBeFalse();
});

it('opens nothing by itself unless asked to', function () {
    config()->set('telescope-lens.integrations.jira.auto', 'off');

    app(IssueRecorder::class)->recordEvent(ticketEvent('crash'));

    expect(jiraCreates())->toBe([]);
});

it('opens one Jira bug for a new unhandled exception, assigned to the default person', function () {
    $recorder = app(IssueRecorder::class);
    $recorder->recordEvent(ticketEvent('crash'));
    $recorder->recordEvent(ticketEvent('crash'));      // the same issue again: no second ticket

    expect(jiraCreates())->toHaveCount(1);
    [$request] = jiraCreates()[0];
    expect($request['fields']['project']['key'])->toBe('OPS')
        ->and($request['fields']['issuetype']['name'])->toBe('Bug')
        ->and($request['fields']['assignee'])->toBe(['accountId' => 'acc-default'])
        ->and($request['fields']['labels'])->toBe(['telescope-lens']);

    $issue = lensIssues()->first();
    expect($issue->external_url)->toBe('https://acme.atlassian.test/browse/OPS-1');
    expect(DB::connection('testing')->table('telescope_lens_issue_activity')->where('issue_id', $issue->id)->value('actor'))->toBe('auto');
});

it('leaves issues below the threshold alone', function () {
    $recorder = app(IssueRecorder::class);

    // Handled: medium. Not enough for "high".
    $recorder->recordEvent(ticketEvent('handled', ['handled' => true]));
    expect(jiraCreates())->toBe([]);

    config()->set('telescope-lens.integrations.jira.auto', 'medium');
    $recorder->recordEvent(ticketEvent('handled-2', ['handled' => true]));
    expect(jiraCreates())->toHaveCount(1);

    // A warning (slow request) only with "all".
    $recorder->recordEvent(ticketEvent('slow', ['type' => 'performance', 'level' => 'warning', 'handled' => null, 'class' => 'perf.slow_request']));
    expect(jiraCreates())->toHaveCount(1);

    config()->set('telescope-lens.integrations.jira.auto', 'all');
    $recorder->recordEvent(ticketEvent('slow-2', ['type' => 'performance', 'level' => 'warning', 'handled' => null, 'class' => 'perf.slow_request']));
    expect(jiraCreates())->toHaveCount(2);
});

it('tickets production only unless told otherwise', function () {
    $recorder = app(IssueRecorder::class);
    $recorder->recordEvent(ticketEvent('staging-crash', ['environment' => 'staging']));
    expect(jiraCreates())->toBe([]);

    config()->set('telescope-lens.integrations.auto_environments', 'production, staging');
    $recorder->recordEvent(ticketEvent('staging-crash-2', ['environment' => 'staging']));
    expect(jiraCreates())->toHaveCount(1);
});

it('gives the bug to the person the issue is assigned to in the dashboard', function () {
    $issue = lensIssue(['environment' => 'production', 'level' => 'error', 'type' => 'exception', 'handled' => false, 'assignee' => 'maya@acme.test']);

    app(\DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class)->create($issue->id, 'jira');

    Http::assertSent(fn ($r) => str_contains($r->url(), '/user/search') && $r['query'] === 'maya@acme.test');
    expect(jiraCreates()[0][0]['fields']['assignee'])->toBe(['accountId' => 'acc-maya']);
});

it('comments on the ticket when a resolved issue comes back', function () {
    $recorder = app(IssueRecorder::class);
    $recorder->recordEvent(ticketEvent('flaky'));
    $issue = lensIssues()->first();
    lensIssues()->where('id', $issue->id)->update(['status' => 'resolved', 'resolved_at' => now()->subHour()->toDateTimeString()]);

    $recorder->recordEvent(ticketEvent('flaky'));

    expect(jiraCreates())->toHaveCount(1);   // still one ticket
    Http::assertSent(fn ($r) => $r->url() === 'https://acme.atlassian.test/rest/api/3/issue/OPS-1/comment'
        && str_contains($r['body']['content'][0]['content'][0]['text'], 'came back after being resolved'));
});

it('stops opening tickets past the hourly cap', function () {
    config()->set('telescope-lens.integrations.auto_max_per_hour', 2);
    $recorder = app(IssueRecorder::class);
    foreach (['a', 'b', 'c', 'd'] as $key) {
        $recorder->recordEvent(ticketEvent("storm-{$key}"));
    }

    expect(jiraCreates())->toHaveCount(2);
});

it('does not let a failing tracker break recording', function () {
    // A separate host: stubs added by a second Http::fake() come after the ones above.
    config()->set('telescope-lens.integrations.jira.url', 'https://broken.atlassian.test');
    Http::fake(['broken.atlassian.test/*' => Http::response(['errorMessages' => ['Field assignee is invalid']], 400)]);

    expect(app(IssueRecorder::class)->recordEvent(ticketEvent('crash')))->toBeTrue();
    expect(lensIssues()->first()->external_url)->toBeNull();
    Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://broken.atlassian.test/rest/api/3/issue'));
});

it('opens the bug in Jira when both trackers are on', function () {
    config()->set('telescope-lens.integrations.github', ['token' => 'gh', 'repository' => 'acme/shop', 'api_url' => 'https://api.github.test', 'auto' => 'high']);
    Http::fake(['api.github.test/*' => Http::response(['html_url' => 'https://github.test/acme/shop/issues/1'], 201)]);

    app(IssueRecorder::class)->recordEvent(ticketEvent('crash'));

    expect(jiraCreates())->toHaveCount(1);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'api.github.test'));
});

it('takes only the Jira user whose address matches exactly', function () {
    config()->set('telescope-lens.integrations.jira.url', 'https://fuzzy.atlassian.test');
    Http::fake([
        'fuzzy.atlassian.test/rest/api/3/user/search*' => Http::response([
            ['accountId' => 'acc-mayan', 'emailAddress' => 'mayan@acme.test'],
            ['accountId' => 'acc-maya', 'emailAddress' => 'Maya@acme.test'],
        ]),
        'fuzzy.atlassian.test/rest/api/3/issue' => Http::response(['key' => 'OPS-9'], 201),
    ]);
    $issue = lensIssue(['assignee' => 'maya@acme.test']);

    app(\DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class)->create($issue->id, 'jira');

    Http::assertSent(fn ($r) => $r->url() === 'https://fuzzy.atlassian.test/rest/api/3/issue' && $r['fields']['assignee'] === ['accountId' => 'acc-maya']);
});

it('opens the bug unassigned when Jira refuses the assignee', function () {
    config()->set('telescope-lens.integrations.jira.url', 'https://strict.atlassian.test');
    Http::fake([
        'strict.atlassian.test/rest/api/3/issue' => Http::sequence()
            ->push(['errors' => ['assignee' => 'User cannot be assigned issues.']], 400)
            ->push(['key' => 'OPS-5'], 201),
    ]);

    app(IssueRecorder::class)->recordEvent(ticketEvent('crash'));

    $creates = Http::recorded(fn ($r) => str_ends_with($r->url(), '/rest/api/3/issue'))->values();
    expect($creates)->toHaveCount(2)
        ->and($creates[0][0]['fields'])->toHaveKey('assignee')
        ->and($creates[1][0]['fields'])->not->toHaveKey('assignee');
    expect(lensIssues()->first()->external_url)->toBe('https://strict.atlassian.test/browse/OPS-5');
});

it('opens tickets from a rule that names a tracker, and never from "every channel"', function () {
    config()->set('telescope-lens.integrations.jira.auto', 'off');
    config()->set('telescope-lens.alerts.enabled', true);
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/x');
    config()->set('telescope-lens.alerts.channels', ['jira' => ['type' => 'jira']]);
    Http::fake(['hooks.slack.test/*' => Http::response('ok')]);

    // No rules: defaults go to every channel, which leaves the tracker out.
    app(IssueRecorder::class)->recordEvent(ticketEvent('noise', ['handled' => true]));
    expect(jiraCreates())->toBe([]);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'hooks.slack.test'));

    config()->set('telescope-lens.alerts.rules', [
        ['name' => 'payments', 'when' => 'new', 'class' => 'RuntimeException', 'handled' => true, 'channels' => ['jira']],
    ]);
    app(IssueRecorder::class)->recordEvent(ticketEvent('handled-payment', ['handled' => true]));
    expect(jiraCreates())->toHaveCount(1);

    // Notices are not about an issue: no ticket.
    app(\DevSarto\TelescopeLens\Services\Alerts\AlertSender::class)->notice(['event' => 'cron.failed', 'headline' => 'x', 'text' => 'y'], ['jira']);
    expect(jiraCreates())->toHaveCount(1);
});

it('posts one comment per regression when both a rule and automatic ticketing run', function () {
    config([
        'telescope-lens.alerts.enabled' => true,
        'telescope-lens.alerts.channels' => ['bugs' => ['type' => 'jira']],
        'telescope-lens.alerts.rules' => [['name' => 'back', 'when' => 'regression', 'channels' => ['bugs']]],
    ]);
    $recorder = app(IssueRecorder::class);
    $recorder->recordEvent(ticketEvent('overlap'));
    foreach ([1, 2] as $expected) {
        lensIssues()->update(['status' => 'resolved', 'resolved_at' => now()->subHour()->toDateTimeString()]);
        $recorder->recordEvent(ticketEvent('overlap'));
        expect(Http::recorded(fn ($r) => str_ends_with($r->url(), '/comment')))->toHaveCount($expected);
    }
});

it('keeps snooze reminders on Slack without commenting or counting a regression', function () {
    config([
        'telescope-lens.alerts.enabled' => true,
        'telescope-lens.alerts.slack.webhook_url' => 'https://hooks.slack.test/wake',
        'telescope-lens.alerts.channels' => ['bugs' => ['type' => 'jira']],
        'telescope-lens.alerts.rules' => [['name' => 'back', 'when' => 'regression', 'channels' => ['bugs', 'slack']]],
    ]);
    Http::fake(['hooks.slack.test/*' => Http::response('ok')]);
    $recorder = app(IssueRecorder::class);
    $recorder->recordEvent(ticketEvent('wake'));
    lensIssues()->update(['status' => 'ignored', 'snooze_until_count' => 2]);
    $recorder->recordEvent(ticketEvent('wake'));

    Http::assertSent(fn ($r) => $r->url() === 'https://hooks.slack.test/wake');
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/comment'));
    expect(lensIssues()->value('status'))->toBe('unresolved')
        ->and(app(DevSarto\TelescopeLens\Services\Issues\IssueRepository::class)->overview()['regressed_24h'])->toBe(0);
});

it('serializes ticket creation and rechecks the link after competing work', function () {
    $issue = lensIssue();
    $tickets = app(DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class);
    $lock = Cache::lock("telescope-lens:ticket:open:{$issue->id}", 60);
    $lock->get();
    try {
        expect(fn () => $tickets->createIfMissing($issue->id, 'jira'))->toThrow(RuntimeException::class);
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }
    $url = $tickets->createIfMissing($issue->id, 'jira');
    expect($tickets->createIfMissing($issue->id, 'jira'))->toBeNull()
        ->and($tickets->create($issue->id, 'jira'))->toBe($url)
        ->and(jiraCreates())->toHaveCount(1);
});

it('allows a failed regression comment to retry and skips a replay after success', function () {
    config()->set('telescope-lens.integrations.jira.url', 'https://retry.atlassian.test');
    Http::fake(['retry.atlassian.test/*' => Http::sequence()->push([], 429)->push(['id' => '1'], 201)]);
    $issue = lensIssue(['external_url' => 'https://retry.atlassian.test/browse/OPS-12', 'regressions' => 1]);
    $tickets = app(DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class);

    expect(fn () => $tickets->commentRegression($issue->id, 'jira', 1))->toThrow(RuntimeException::class);
    $tickets->commentRegression($issue->id, 'jira', 1);
    $tickets->commentRegression($issue->id, 'jira', 1);
    Http::assertSentCount(2);
});

it('replays a successful create locally after the issue link write fails', function () {
    $issue = lensIssue();
    $tickets = app(DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class);
    $fail = true;
    DB::connection('testing')->beforeExecuting(function ($sql) use (&$fail) {
        if ($fail && str_starts_with(strtolower($sql), 'update') && str_contains($sql, 'external_url')) {
            $fail = false;
            throw new RuntimeException('link write failed');
        }
    });

    expect(fn () => $tickets->createIfMissing($issue->id, 'jira'))->toThrow(RuntimeException::class, 'link write failed');
    Cache::flush();
    $url = $tickets->createIfMissing($issue->id, 'jira');
    expect($url)->toBe('https://acme.atlassian.test/browse/OPS-1')
        ->and(lensIssues()->value('external_url'))->toBe($url)
        ->and(jiraCreates())->toHaveCount(1);
});

it('holds uncertain creates across retries until an operator links the existing ticket', function () {
    $issue = lensIssue();
    $tickets = app(DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class);
    config()->set('telescope-lens.integrations.jira.url', 'https://gateway.test');
    Http::fake(['gateway.test/*' => Http::response([], 504)]);

    foreach ([1, 2] as $attempt) {
        expect(fn () => $tickets->createIfMissing($issue->id, 'jira'))->toThrow(RuntimeException::class, 'Check the tracker');
        $this->travel(2)->minutes();
        Cache::flush();
    }
    $id = DB::connection('testing')->table('telescope_lens_ticket_deliveries')->value('id');
    Artisan::call('telescope-lens:status');
    expect(Artisan::output())->toMatch('/Ticket writes to check\W+1 — check the tracker/');
    $this->artisan('telescope-lens:tickets:reconcile')->assertSuccessful();
    $this->artisan("telescope-lens:tickets:reconcile {$id} --commented")->assertExitCode(2);
    $this->artisan("telescope-lens:tickets:reconcile {$id} --url=https://gateway.test/browse/OPS-7")->assertSuccessful();
    Artisan::call('telescope-lens:status');
    expect(Artisan::output())->toMatch('/Ticket writes to check\W+0/');
    expect(lensIssues()->value('external_url'))->toBe('https://gateway.test/browse/OPS-7')
        ->and($tickets->createIfMissing($issue->id, 'jira'))->toBeNull();
    Http::assertSentCount(1);
});

it('does not repeat an uncertain comment after cache expiry or a worker restart', function () {
    config()->set('telescope-lens.integrations.jira.url', 'https://uncertain.test');
    Http::fake(['uncertain.test/*' => Http::response([], 503)]);
    $issue = lensIssue(['external_url' => 'https://uncertain.test/browse/OPS-12', 'regressions' => 1]);
    $tickets = app(DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class);
    foreach ([1, 2] as $attempt) {
        expect(fn () => $tickets->commentRegression($issue->id, 'jira', 1))->toThrow(RuntimeException::class, 'Check the tracker');
        Cache::flush();
        $this->travel(2)->days();
    }

    $id = DB::connection('testing')->table('telescope_lens_ticket_deliveries')->value('id');
    $this->artisan("telescope-lens:tickets:reconcile {$id} --commented")->assertSuccessful();
    $tickets->commentRegression($issue->id, 'jira', 1);
    Http::assertSentCount(1);
});

it('requires explicit confirmation before releasing an abandoned reservation', function () {
    $issue = lensIssue();
    $records = DB::connection('testing')->table('telescope_lens_ticket_deliveries');
    $id = $records->insertGetId([
        'issue_id' => $issue->id, 'operation' => 'create', 'target' => 'jira', 'started_at' => now(),
    ]);
    $tickets = app(DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class);
    $this->artisan("telescope-lens:tickets:reconcile {$id} --missing")->assertFailed();
    $this->travel(2)->minutes();
    config()->set('telescope-lens.integrations.github', ['token' => 'fake', 'repository' => 'acme/test']);
    Http::preventStrayRequests();
    expect($tickets->createIfMissing($issue->id, 'github'))->toBeNull();
    expect(fn () => $tickets->createIfMissing($issue->id, 'jira'))->toThrow(RuntimeException::class, 'Check the tracker');
    $this->artisan("telescope-lens:tickets:reconcile {$id} --missing")->assertSuccessful();
    Http::assertNothingSent();
    expect($tickets->createIfMissing($issue->id, 'jira'))->toBe('https://acme.atlassian.test/browse/OPS-1');
    Http::assertSentCount(1);
});

it('removes an issue\'s ticket delivery records when the issue is deleted', function () {
    $issue = lensIssue();
    $other = lensIssue();
    $deliveries = DB::connection('testing')->table('telescope_lens_ticket_deliveries');
    foreach ([$issue, $other] as $row) {
        $deliveries->insert(['issue_id' => $row->id, 'target' => 'jira', 'operation' => 'create', 'started_at' => now(), 'result' => 'https://x.test/browse/OPS-1']);
    }

    app(DevSarto\TelescopeLens\Services\Issues\IssueRepository::class)->delete([$issue->id]);

    expect($deliveries->pluck('issue_id')->map(fn ($id) => (int) $id)->all())->toBe([(int) $other->id]);
});
