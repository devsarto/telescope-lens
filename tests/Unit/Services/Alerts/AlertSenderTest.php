<?php

use DevSarto\TelescopeLens\Jobs\SendIssueAlertJob;
use DevSarto\TelescopeLens\Mail\IssueAlertMail;
use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('app.name', 'Acme Shop');
    config()->set('app.url', 'https://shop.test');
});

it('sends nothing when no channel is configured', function () {
    Mail::fake();
    Http::fake();

    expect(app(AlertSender::class)->send(lensIssue(), 'new'))->toBe([]);

    Mail::assertNothingSent();
    Http::assertNothingSent();
});

it('posts a Slack message with the issue and a link back to it', function () {
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/services/T/B/x');
    Http::fake(['hooks.slack.test/*' => Http::response('ok')]);

    $issue   = lensIssue(['last_release' => 'v2.3.1']);
    $results = app(AlertSender::class)->send($issue, 'new');

    expect($results)->toBe(['slack' => true]);

    Http::assertSent(function (Request $request) use ($issue) {
        $body = $request->data();

        return $request->url() === 'https://hooks.slack.test/services/T/B/x'
            && str_contains($body['text'], 'New issue in Acme Shop (testing): PaymentFailed: Card was declined')
            && $body['blocks'][0]['text']['text'] === 'New issue · Acme Shop (testing)'
            && str_contains(json_encode($body['blocks'], JSON_UNESCAPED_SLASHES), 'POST /checkout')
            && str_contains(json_encode($body['blocks']), 'v2.3.1')
            && str_ends_with($body['blocks'][3]['elements'][0]['url'], "/telescope-lens?view=issues&issue={$issue->id}");
    });
});

it('escapes exception text for Slack', function () {
    $issue = lensIssue(['message' => 'Bad <!channel> & <https://evil.test|click> `x`', 'culprit' => 'GET /a`b']);

    $message = app(AlertSender::class)->slackMessage(app(AlertSender::class)->payload($issue, 'new'));
    $json    = json_encode($message, JSON_UNESCAPED_SLASHES);

    expect($json)->not->toContain('<!channel>');
    expect($json)->not->toContain('<https://evil.test');
    expect($json)->toContain('&lt;!channel&gt; &amp; &lt;https://evil.test|click&gt;');
    // A backtick inside an inline code span would end it early.
    expect($json)->toContain("`GET /a'b`");
});

it('sends mail to every configured recipient', function () {
    Mail::fake();
    config()->set('telescope-lens.alerts.mail.to', ['dev@example.com', 'oncall@example.com']);

    $results = app(AlertSender::class)->send(lensIssue(), 'regression');

    expect($results)->toBe(['mail' => true]);
    Mail::assertSent(IssueAlertMail::class, function (IssueAlertMail $mail) {
        return $mail->hasTo('dev@example.com')
            && $mail->hasTo('oncall@example.com')
            && $mail->payload['reason'] === 'regression';
    });
});

it('renders the mail with the exception text escaped', function () {
    $issue   = lensIssue(['message' => '<script>alert(1)</script> failed for order #5']);
    $mail    = new IssueAlertMail(app(AlertSender::class)->payload($issue, 'new'));
    $html    = $mail->render();

    expect($html)->toContain('New issue');
    expect($html)->toContain('App\\Exceptions\\PaymentFailed');
    expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt; failed for order #5');
    expect($html)->not->toContain('<script>alert(1)</script>');
    expect($html)->toContain('view=issues&amp;issue=' . $issue->id);

    $mail->assertHasSubject('[Acme Shop · testing] New issue: PaymentFailed — <script>alert(1)</script> failed for order #5');
});

it('posts a signed JSON payload to the generic webhook', function () {
    config()->set('telescope-lens.alerts.webhook.url', 'https://ops.test/hooks/lens');
    config()->set('telescope-lens.alerts.webhook.secret', 's3cret');
    Http::fake(['ops.test/*' => Http::response('', 204)]);

    $issue = lensIssue();
    app(AlertSender::class)->send($issue, 'new');

    Http::assertSent(function (Request $request) use ($issue) {
        $header = $request->header('X-Telescope-Lens-Signature')[0];
        $data   = json_decode($request->body(), true);

        return AlertSender::verifySignature($request->body(), $header, 's3cret')
            && ! AlertSender::verifySignature($request->body(), $header, 'wrong-secret')
            && ! AlertSender::verifySignature($request->body() . ' ', $header, 's3cret')
            && $data['event'] === 'issue.new'
            && $data['issue']['id'] === (int) $issue->id
            && $data['issue']['exception_class'] === 'App\\Exceptions\\PaymentFailed'
            && $data['environment'] === 'testing';
    });
});

it('reports the current-hour count in a spike alert', function () {
    $issue = lensIssue();
    DB::connection('testing')->table('telescope_lens_issue_stats')->insert([
        'issue_id' => $issue->id, 'bucket' => now()->startOfHour()->toDateTimeString(), 'count' => 73,
    ]);

    $payload = app(AlertSender::class)->payload($issue, 'spike');

    expect($payload['headline'])->toBe('Spike — 73 occurrences in the last hour');
    expect($payload['issue']['occurrences_this_hour'])->toBe(73);
});

it('reports a failing channel without throwing and still delivers the others', function () {
    Mail::fake();
    config()->set('telescope-lens.alerts.mail.to', ['dev@example.com']);
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/down');
    Http::fake(['hooks.slack.test/*' => Http::response('no_service', 500)]);

    $results = app(AlertSender::class)->send(lensIssue(), 'new');

    expect($results['mail'])->toBeTrue();
    expect($results['slack'])->toBeString();
    Mail::assertSent(IssueAlertMail::class);
});

it('can restrict delivery to selected channels', function () {
    Mail::fake();
    config()->set('telescope-lens.alerts.mail.to', ['dev@example.com']);
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/x');
    Http::fake(['hooks.slack.test/*' => Http::response('ok')]);

    $results = app(AlertSender::class)->send(lensIssue(), 'new', ['slack']);

    expect(array_keys($results))->toBe(['slack']);
    Mail::assertNothingSent();
});

// ─── The queued job ──────────────────────────────────────────────────────────

it('the alert job delivers through the sender', function () {
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/x');
    Http::fake(['hooks.slack.test/*' => Http::response('ok')]);

    $issue = lensIssue();
    (new SendIssueAlertJob((int) $issue->id, 'new'))->handle(app(AlertSender::class));

    Http::assertSentCount(1);
});

it('the alert job never throws — not for a missing issue, not for a broken sender', function () {
    $sender = Mockery::mock(AlertSender::class);
    $sender->shouldReceive('send')->andThrow(new RuntimeException('SMTP exploded'));

    $issue = lensIssue();

    expect(fn () => (new SendIssueAlertJob(999999, 'new'))->handle($sender))->not->toThrow(Throwable::class);
    expect(fn () => (new SendIssueAlertJob((int) $issue->id, 'new'))->handle($sender))->not->toThrow(Throwable::class);
});

it('the alert job goes to the configured alert queue', function () {
    config()->set('telescope-lens.alerts.queue.connection', 'redis');
    config()->set('telescope-lens.alerts.queue.name', 'alerts');

    $job = new SendIssueAlertJob(1, 'new');

    expect($job->connection)->toBe('redis');
    expect($job->queue)->toBe('alerts');
});

it('refuses a webhook signature that is too old to be a fresh delivery', function () {
    $body   = '{"event":"issue.new"}';
    $header = AlertSender::signature($body, 's3cret', now()->subMinutes(10)->getTimestamp());

    expect(AlertSender::verifySignature($body, $header, 's3cret'))->toBeFalse();
    expect(AlertSender::verifySignature($body, $header, 's3cret', 0))->toBeTrue();       // age check off
    expect(AlertSender::verifySignature($body, 'sha256=abc', 's3cret'))->toBeFalse();    // not our format
    expect(AlertSender::verifySignature($body, null, 's3cret'))->toBeFalse();
});
