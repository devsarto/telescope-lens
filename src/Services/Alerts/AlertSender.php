<?php

namespace DevSarto\TelescopeLens\Services\Alerts;

use DevSarto\TelescopeLens\Mail\IssueAlertMail;
use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Formats an issue alert and delivers it to mail, Slack and a generic webhook.
 *
 * Exception messages are untrusted text: they are escaped for each channel
 * here (Slack mrkdwn) or by Blade (mail).
 */
class AlertSender
{
    use UsesTelescopeDatabase;

    /**
     * @param  object             $issue     Row from telescope_lens_issues (or an object shaped like one).
     * @param  list<string>|null  $channels  Restrict to these channels; null = all configured.
     * @return array<string, true|string>    Channel → true on success, error message on failure.
     */
    public function send(object $issue, string $reason, ?array $channels = null): array
    {
        $configured = app(AlertDispatcher::class)->channels();
        $targets    = $channels === null ? $configured : array_values(array_intersect($configured, $channels));
        $payload    = $this->payload($issue, $reason);
        $results    = [];

        foreach ($targets as $channel) {
            try {
                match ($channel) {
                    'mail'    => $this->sendMail($payload),
                    'slack'   => $this->sendSlack($payload),
                    'webhook' => $this->sendWebhook($payload),
                };
                $results[$channel] = true;
            } catch (\Throwable $e) {
                $results[$channel] = $e->getMessage();
                Log::warning("telescope-lens: {$channel} alert failed", [
                    'issue_id'  => $issue->id ?? null,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $results;
    }

    /**
     * A plain notice that is not about one issue (for example "alert limit reached").
     *
     * @param  array{event: string, headline: string, text: string}  $notice
     * @return array<string, true|string>
     */
    public function notice(array $notice): array
    {
        $app     = (string) config('app.name', 'Laravel');
        $env     = (string) app()->environment();
        $url     = url(trim((string) config('telescope-lens.route.prefix', 'telescope-lens'), '/')) . '?view=issues';
        $results = [];

        foreach (app(AlertDispatcher::class)->channels() as $channel) {
            try {
                match ($channel) {
                    'mail' => $this->mailer()->raw(
                        $notice['text'] . "\n\n" . $url,
                        fn ($message) => $message
                            ->to(array_values(array_filter((array) config('telescope-lens.alerts.mail.to', []))))
                            ->subject("[{$app} · {$env}] {$notice['headline']}"),
                    ),
                    'slack' => Http::timeout($this->timeout())->connectTimeout($this->timeout())->asJson()
                        ->post((string) config('telescope-lens.alerts.slack.webhook_url'), [
                            'text' => "*{$notice['headline']}* — {$app} ({$env})\n{$notice['text']}\n<{$url}|Open the issue list>",
                        ])->throw(),
                    'webhook' => $this->sendWebhook([
                        'event'       => $notice['event'],
                        'headline'    => $notice['headline'],
                        'text'        => $notice['text'],
                        'app'         => $app,
                        'environment' => $env,
                        'url'         => $url,
                        'sent_at'     => now()->toIso8601String(),
                    ]),
                };
                $results[$channel] = true;
            } catch (\Throwable $e) {
                $results[$channel] = $e->getMessage();
                Log::warning("telescope-lens: {$channel} notice failed", ['exception' => $e->getMessage()]);
            }
        }

        return $results;
    }

    /** Channel-neutral description of the alert. Also the body of the generic webhook. */
    public function payload(object $issue, string $reason): array
    {
        $id         = (int) ($issue->id ?? 0);
        $thisHour   = $reason === AlertDispatcher::REASON_SPIKE ? app(\DevSarto\TelescopeLens\Services\Issues\IssueRecorder::class)->occurrencesInLastHour($id) : null;

        // Exception text leaves the server here (inboxes, Slack, third-party webhooks), and a
        // QueryException message carries the SQL with its bound values.
        $scrub = fn (?string $text): ?string => $text !== null && config('telescope-lens.privacy.redact_alerts', true)
            ? app(Redactor::class)->mask($text)
            : $text;
        $shortClass = $this->shortClass((string) ($issue->exception_class ?? 'Exception'));

        $headline = match ($reason) {
            AlertDispatcher::REASON_NEW        => 'New issue',
            AlertDispatcher::REASON_REGRESSION => 'Regression — a resolved issue is back',
            AlertDispatcher::REASON_SPIKE      => 'Spike — ' . number_format((int) $thisHour) . ' occurrences in the last hour',
            default                            => 'Test alert',
        };

        return [
            'event'       => 'issue.' . $reason,
            'reason'      => $reason,
            'headline'    => $headline,
            'app'         => (string) config('app.name', 'Laravel'),
            'environment' => (string) ($issue->environment ?? app()->environment()),
            'url'         => $this->issueUrl($id),
            'sent_at'     => now()->toIso8601String(),
            'issue'       => [
                'id'                    => $id,
                'status'                => $issue->status ?? null,
                'exception_class'       => $issue->exception_class ?? null,
                'short_class'           => $shortClass,
                'message'               => $scrub(mb_substr((string) ($issue->message ?? ''), 0, 1000)),
                'culprit'               => $scrub($issue->culprit ?? null),
                'file'                  => $issue->file ?? null,
                'line'                  => $issue->line ?? null,
                'occurrences'           => (int) ($issue->occurrences ?? 0),
                'occurrences_this_hour' => $thisHour,
                'users_affected'        => (int) ($issue->users_affected ?? 0),
                'first_seen_at'         => $issue->first_seen_at ?? null,
                'last_seen_at'          => $issue->last_seen_at ?? null,
                'first_release'         => $issue->first_release ?? null,
                'last_release'          => $issue->last_release ?? null,
                'regressions'           => (int) ($issue->regressions ?? 0),
            ],
        ];
    }

    public function issueUrl(int $issueId): string
    {
        $prefix = trim((string) config('telescope-lens.route.prefix', 'telescope-lens'), '/');

        return url($prefix) . '?view=issues&issue=' . $issueId;
    }

    private function sendMail(array $payload): void
    {
        $to = array_values(array_filter((array) config('telescope-lens.alerts.mail.to', [])));

        $this->mailer()->to($to)->send(new IssueAlertMail($payload));
    }

    private function mailer(): \Illuminate\Contracts\Mail\Mailer
    {
        $mailer = config('telescope-lens.alerts.mail.mailer');

        return $mailer ? Mail::mailer($mailer) : Mail::mailer();
    }

    private function sendSlack(array $payload): void
    {
        Http::timeout($this->timeout())
            ->connectTimeout($this->timeout())
            ->asJson()
            ->post((string) config('telescope-lens.alerts.slack.webhook_url'), $this->slackMessage($payload))
            ->throw();
    }

    private function sendWebhook(array $payload): void
    {
        $body    = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $headers = ['User-Agent' => 'telescope-lens'];

        if ($secret = config('telescope-lens.alerts.webhook.secret')) {
            // Stripe-style: the timestamp is part of what is signed, so a receiver can refuse
            // a captured request that is replayed later.
            $timestamp = now()->getTimestamp();
            $headers['X-Telescope-Lens-Signature'] = self::signature((string) $body, (string) $secret, $timestamp);
        }

        Http::timeout($this->timeout())
            ->connectTimeout($this->timeout())
            ->withHeaders($headers)
            ->withBody((string) $body, 'application/json')
            ->post((string) config('telescope-lens.alerts.webhook.url'))
            ->throw();
    }

    /** `t=<unix time>,v1=<hex hmac-sha256 of "<t>.<body>">` */
    public static function signature(string $body, string $secret, int $timestamp): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * For the receiving side: is this header a valid, recent signature of this body?
     *
     * @param  int  $tolerance  Seconds a signature stays acceptable; 0 disables the age check.
     */
    public static function verifySignature(string $body, ?string $header, string $secret, int $tolerance = 300): bool
    {
        if (preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', (string) $header, $m) !== 1) {
            return false;
        }

        if ($tolerance > 0 && abs(now()->getTimestamp() - (int) $m[1]) > $tolerance) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1] . '.' . $body, $secret), $m[2]);
    }

    /** Slack Block Kit message with a plain-text fallback for notifications. */
    public function slackMessage(array $payload): array
    {
        $issue   = $payload['issue'];
        $esc     = fn (?string $s): string => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string) $s);
        $code    = fn (?string $s): string => '`' . str_replace('`', "'", $esc($s)) . '`';
        $context = "{$payload['app']} ({$payload['environment']})";
        $message = trim((string) $issue['message']) !== '' ? mb_substr((string) $issue['message'], 0, 500) : '(no message)';

        $fields = [
            ['type' => 'mrkdwn', 'text' => "*Occurrences*\n" . number_format($issue['occurrences']) . ' · ' . number_format($issue['users_affected']) . ' user(s)'],
            ['type' => 'mrkdwn', 'text' => "*First seen*\n" . $esc((string) $issue['first_seen_at'])],
        ];
        if (! empty($issue['culprit'])) {
            $fields[] = ['type' => 'mrkdwn', 'text' => "*While*\n" . $code(mb_substr((string) $issue['culprit'], 0, 200))];
        }
        if (! empty($issue['file'])) {
            $fields[] = ['type' => 'mrkdwn', 'text' => "*Where*\n" . $code($issue['file'] . ($issue['line'] ? ':' . $issue['line'] : ''))];
        }
        if (! empty($issue['last_release'])) {
            $fields[] = ['type' => 'mrkdwn', 'text' => "*Release*\n" . $code((string) $issue['last_release'])];
        }

        return [
            'text'   => "{$payload['headline']} in {$esc($context)}: {$esc($issue['short_class'])}: {$esc(mb_substr($message, 0, 200))}",
            'blocks' => [
                ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => mb_substr("{$payload['headline']} · {$context}", 0, 150), 'emoji' => false]],
                ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*' . $esc((string) $issue['exception_class']) . "*\n" . $esc($message)]],
                ['type' => 'section', 'fields' => $fields],
                ['type' => 'actions', 'elements' => [[
                    'type' => 'button',
                    'text' => ['type' => 'plain_text', 'text' => 'Open issue'],
                    'url'  => $payload['url'],
                ]]],
            ],
        ];
    }

    private function shortClass(string $class): string
    {
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }

    private function timeout(): int
    {
        return max(1, (int) config('telescope-lens.alerts.timeout', 5));
    }
}
