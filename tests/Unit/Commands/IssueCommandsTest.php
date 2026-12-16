<?php

use DevSarto\TelescopeLens\Mail\IssueAlertMail;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

it('lists open issues', function () {
    lensIssue(['occurrences' => 1234]);
    lensIssue(['status' => 'ignored', 'exception_class' => 'App\\Exceptions\\Noise']);

    expect(Artisan::call('telescope-lens:issues'))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('PaymentFailed')->toContain('1,234')->toContain('1 ignored')->not->toContain('Noise');
});

it('outputs issues as JSON', function () {
    lensIssue();

    Artisan::call('telescope-lens:issues', ['--json' => true]);
    $data = json_decode(Artisan::output(), true);

    expect($data['issues'])->toHaveCount(1);
    expect($data['counts']['unresolved'])->toBe(1);
});

it('resolves and reopens issues from the command line', function () {
    $issue = lensIssue();

    Artisan::call('telescope-lens:issues', ['--resolve' => [$issue->id]]);
    $row = lensIssues()->where('id', $issue->id)->first();
    expect($row->status)->toBe('resolved');
    expect($row->resolved_by)->toBe('cli');

    Artisan::call('telescope-lens:issues', ['--reopen' => [$issue->id]]);
    expect(lensIssues()->where('id', $issue->id)->value('status'))->toBe('unresolved');

    Artisan::call('telescope-lens:issues', ['--resolve' => ['999999']]);
    expect(Artisan::output())->toContain('not found');
});

it('backfills issues from exceptions Telescope already holds, once', function () {
    foreach ([1, 2, 3] as $i) {
        $batch = "batch-backfill-{$i}";
        TelescopeEntryFactory::new()->type('request')->batchId($batch)
            ->content(['method' => 'POST', 'uri' => '/orders', 'response_status' => 500])->create();
        TelescopeEntryFactory::new()->type('exception')->batchId($batch)->content([
            'class' => 'App\\Exceptions\\OrderFailed', 'message' => "Order {$i} failed",
            'file' => base_path('app/Orders.php'), 'line' => 10, 'trace' => [],
        ])->create();
    }

    Mail::fake();
    config()->set('telescope-lens.alerts.mail.to', ['oncall@example.com']);

    expect(Artisan::call('telescope-lens:issues:backfill'))->toBe(0);

    expect(lensIssues()->count())->toBe(1);
    $issue = lensIssues()->first();
    expect((int) $issue->occurrences)->toBe(3);
    expect($issue->culprit)->toBe('POST /orders');
    Mail::assertNothingSent();   // history must not page anyone

    // Running it again must not double count.
    Artisan::call('telescope-lens:issues:backfill');
    expect((int) lensIssues()->first()->occurrences)->toBe(3);
});

it('adds older history to an issue that live capture recorded first, and only once', function () {
    $entries = [];
    foreach (['2026-01-01 10:00:00', '2026-01-02 10:00:00', '2026-01-03 10:00:00', '2026-01-04 10:00:00'] as $at) {
        $entries[] = TelescopeEntryFactory::new()->type('exception')->createdAt($at)->content([
            'class' => 'App\\Exceptions\\OrderFailed', 'message' => 'Order failed',
            'file' => base_path('app/Orders.php'), 'line' => 10, 'trace' => [],
        ])->create();
    }

    // The package was installed on day 4: live capture counted only the newest entry.
    app(IssueRecorder::class)->record([$entries[3]], alert: false);
    expect((int) lensIssues()->first()->occurrences)->toBe(1);

    Artisan::call('telescope-lens:issues:backfill');

    $issue = lensIssues()->first();
    expect((int) $issue->occurrences)->toBe(4);
    expect((string) $issue->first_seen_at)->toStartWith('2026-01-01 10:00:00');
    expect((string) $issue->last_seen_at)->toStartWith('2026-01-04 10:00:00');

    // A second pass finds everything already counted.
    Artisan::call('telescope-lens:issues:backfill');
    expect((int) lensIssues()->first()->occurrences)->toBe(4);
});

it('prunes old resolved issues and keeps unresolved ones', function () {
    $old = now()->subDays(120)->toDateTimeString();
    $resolved   = lensIssue(['status' => 'resolved', 'last_seen_at' => $old]);
    $unresolved = lensIssue(['status' => 'unresolved', 'last_seen_at' => $old]);
    $recent     = lensIssue(['status' => 'resolved']);

    expect(Artisan::call('telescope-lens:issues:prune'))->toBe(0);

    expect(lensIssues()->pluck('id')->all())->toEqualCanonicalizing([$unresolved->id, $recent->id]);
    expect(Artisan::output())->toContain('Deleted 1 issue(s)');
});

it('alerts:test explains what to configure when no channel is set', function () {
    expect(Artisan::call('telescope-lens:alerts:test'))->toBe(1);
    expect(Artisan::output())->toContain('TELESCOPE_LENS_ALERT_SLACK_WEBHOOK')->toContain('TELESCOPE_LENS_ALERT_MAIL_TO');
});

it('alerts:test sends a sample alert to every configured channel', function () {
    Mail::fake();
    Http::fake(['hooks.slack.test/*' => Http::response('ok')]);
    config()->set('telescope-lens.alerts.mail.to', ['oncall@example.com']);
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/services/T/B/X');

    expect(Artisan::call('telescope-lens:alerts:test'))->toBe(0);

    Mail::assertSent(IssueAlertMail::class, fn ($mail) => $mail->hasTo('oncall@example.com'));
    Http::assertSent(fn ($request) => str_contains($request->url(), 'hooks.slack.test')
        && str_contains($request->body(), 'test alert'));
    expect(DB::connection('testing')->table('telescope_lens_issues')->count())->toBe(0);
});

it('alerts:test fails and shows the reason when a channel rejects the message', function () {
    Http::fake(['hooks.slack.test/*' => Http::response('invalid_token', 403)]);
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/services/T/B/X');

    expect(Artisan::call('telescope-lens:alerts:test'))->toBe(1);
    expect(Artisan::output())->toContain('failed')->toContain('403');
});

it('status shows issue counts and alert channels', function () {
    lensIssue();
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/services/T/B/X');
    config()->set('telescope-lens.vector_store.driver', 'pgvector');

    expect(Artisan::call('telescope-lens:status'))->toBe(0);
    expect(Artisan::output())->toContain('1 unresolved')->toContain('slack');
});
