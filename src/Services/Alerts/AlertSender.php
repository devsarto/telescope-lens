<?php

namespace DevSarto\TelescopeLens\Services\Alerts;

use DevSarto\TelescopeLens\Support\LensLog;
use DevSarto\TelescopeLens\Mail\IssueAlertMail;
use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\Http;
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
     * @param  list<string>|null  $channels  Restrict to these channel names; null = all configured.
     * @return array<string, true|string>    Channel → true on success, error message on failure.
     */
    public function send(object $issue, string $reason, ?array $channels = null, array $extra = [], ?int $regression = null): array
    {
        return PerformanceRecorder::outside(fn () => $this->sendNow($issue, $reason, $channels, $extra, $regression));
    }

    /** @return array<string, true|string> */
    private function sendNow(object $issue, string $reason, ?array $channels, array $extra, ?int $regression): array
    {
        $payload = $this->payload($issue, $reason) + $extra;
        $results = [];

        foreach ($this->targets($channels) as $name => $channel) {
            try {
                match ($channel['type']) {
                    'mail'      => $this->mailer($channel)->to($channel['to'])->send(new IssueAlertMail($payload)),
                    'slack'     => $this->post($channel['webhook_url'], $this->slackMessage($payload)),
                    'teams'     => $this->post($channel['webhook_url'], $this->teamsMessage($payload)),
                    'discord'   => $this->post($channel['webhook_url'], $this->discordMessage($payload)),
                    'pagerduty' => $this->post($this->pagerDutyUrl($channel), $this->pagerDutyEvent($payload, $channel)),
                    'webhook'   => $this->sendWebhook($payload, $channel),
                    'jira', 'github' => $this->ticket($issue, $channel['type'], $regression),
                };
                $results[$name] = true;
            } catch (\Throwable $e) {
                $results[$name] = $this->failure($e);
                LensLog::warning("{$name} alert failed", [
                    'issue_id'  => $issue->id ?? null,
                    'exception' => $results[$name],
                ]);
            }
        }

        app(AlertHistory::class)->record(
            isset($issue->id) ? (int) $issue->id : null,
            $reason,
            "{$payload['headline']} · {$payload['issue']['short_class']}: {$payload['issue']['message']}",
            $results,
        );

        return $results;
    }

    /**
     * A plain notice that is not about one issue (alert limit reached, an application went
     * silent, the daily digest).
     *
     * @param  array{event: string, headline: string, text: string}  $notice
     * @param  list<string>|null  $channels  Null = all configured.
     * @return array<string, true|string>
     */
    public function notice(array $notice, ?array $channels = null): array
    {
        return PerformanceRecorder::outside(fn () => $this->noticeNow($notice, $channels));
    }

    /** @return array<string, true|string> */
    private function noticeNow(array $notice, ?array $channels): array
    {
        // A failed task's error or an issue's message can be in it: scrubbed as an issue's alert is.
        $notice['headline'] = (string) $this->scrub($notice['headline']);
        $notice['text']     = (string) $this->scrub($notice['text']);

        $app     = (string) config('app.name', 'Laravel');
        $env     = (string) app()->environment();
        $url     = url(trim((string) config('telescope-lens.route.prefix', 'telescope-lens'), '/')) . '?view=issues';
        $results = [];
        $title   = "{$notice['headline']} — {$app} ({$env})";

        foreach ($this->targets($channels) as $name => $channel) {
            if (in_array($channel['type'], AlertChannels::TICKET_TYPES, true)) {
                continue;   // a notice is not about one issue: nothing to open a ticket for
            }
            try {
                match ($channel['type']) {
                    'mail' => $this->mailer($channel)->raw(
                        $notice['text'] . "\n\n" . $url,
                        fn ($message) => $message->to($channel['to'])->subject("[{$app} · {$env}] {$notice['headline']}"),
                    ),
                    'slack'   => $this->post($channel['webhook_url'], [
                        'text' => '*' . $this->slackEscape($notice['headline']) . '* — ' . $this->slackEscape("{$app} ({$env})") . "\n" . $this->slackEscape($notice['text']) . "\n<{$url}|Open the issue list>",
                    ]),
                    'teams'   => $this->post($channel['webhook_url'], $this->adaptiveCard($title, $notice['text'], [], $url, 'Open the issue list')),
                    'discord' => $this->post($channel['webhook_url'], [
                        'content' => null,
                        'embeds'  => [['title' => mb_substr($title, 0, 256), 'description' => mb_substr($notice['text'], 0, 4000), 'url' => $url]],
                        'allowed_mentions' => ['parse' => []],
                    ]),
                    'pagerduty' => $this->post($this->pagerDutyUrl($channel), [
                        'routing_key'  => $channel['routing_key'],
                        'event_action' => 'trigger',
                        'dedup_key'    => 'telescope-lens:' . $notice['event'] . ':' . ($notice['key'] ?? sha1($notice['text'])),
                        'payload'      => [
                            'summary'  => mb_substr($title . ': ' . $notice['text'], 0, 1024),
                            'source'   => $app,
                            'severity' => $channel['severity'] ?? 'error',
                            'custom_details' => ['environment' => $env],
                        ],
                        'links' => [['href' => $url, 'text' => 'Open the issue list']],
                    ]),
                    'webhook' => $this->sendWebhook([
                        'event'       => $notice['event'],
                        'headline'    => $notice['headline'],
                        'text'        => $notice['text'],
                        'app'         => $app,
                        'environment' => $env,
                        'url'         => $url,
                        'sent_at'     => now()->toIso8601String(),
                    ], $channel),
                };
                $results[$name] = true;
            } catch (\Throwable $e) {
                $results[$name] = $this->failure($e);
                LensLog::warning("{$name} notice failed", ['exception' => $results[$name]]);
            }
        }

        app(AlertHistory::class)->record(null, (string) $notice['event'], (string) $notice['headline'], $results);

        return $results;
    }

    /** @return array<string, array> */
    private function targets(?array $channels): array
    {
        $all = app(AlertChannels::class)->all();

        // "Every channel" means every place that is told; opening tickets has to be asked for by name.
        return $channels === null
            ? array_filter($all, fn ($c) => ! in_array($c['type'], AlertChannels::TICKET_TYPES, true))
            : array_intersect_key($all, array_flip($channels));
    }

    /**
     * A rule sent this issue to a tracker: open its ticket, or, when it came back and
     * already has one, comment on it. Any other alert on an issue that has a ticket is a no-op.
     */
    private function ticket(object $issue, string $target, ?int $regression): void
    {
        $tickets = app(\DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class);
        $linked  = (string) ($issue->external_url ?? '');

        if ($linked === '') {
            $tickets->createIfMissing((int) $issue->id, $target, 'rule');
        } elseif ($regression !== null && $tickets::targetOf($linked) === $target) {
            $tickets->commentRegression((int) $issue->id, $target, $regression);
        }
    }

    /** Channel-neutral description of the alert. Also the body of the generic webhook. */
    public function payload(object $issue, string $reason): array
    {
        $id         = (int) ($issue->id ?? 0);
        $thisHour   = $reason === AlertDispatcher::REASON_SPIKE ? app(\DevSarto\TelescopeLens\Services\Issues\IssueRecorder::class)->occurrencesInLastHour($id) : null;

        // Exception text leaves the server here (inboxes, Slack, third-party webhooks), and a
        // QueryException message carries the SQL with its bound values.
        $scrub = fn (?string $text): ?string => $this->scrub($text);
        $shortClass = $this->shortClass((string) ($issue->exception_class ?? 'Exception'));

        $headline = match ($reason) {
            AlertDispatcher::REASON_NEW        => 'New issue',
            AlertDispatcher::REASON_REGRESSION => 'Regression — a resolved issue is back',
            AlertDispatcher::REASON_SPIKE      => 'Spike — ' . number_format((int) $thisHour) . ' occurrences in the last hour',
            'users'                            => number_format((int) ($issue->users_affected ?? 0)) . ' users affected',
            'unresolved_for'                   => 'Still unresolved since ' . \Carbon\Carbon::parse((string) (($issue->regressed_at ?? null) ?: ($issue->first_seen_at ?? 'now')))->diffForHumans(),
            default                            => 'Test alert',
        };

        return [
            'event'       => 'issue.' . $reason,
            'reason'      => $reason,
            'headline'    => $headline,
            // On a monitor the issue belongs to the application that reported it.
            'app'         => (string) (($issue->app ?? '') ?: config('app.name', 'Laravel')),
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
                'level'                 => $issue->level ?? 'error',
                'app'                   => (string) ($issue->app ?? ''),
                'assignee'              => $issue->assignee ?? null,
            ],
        ];
    }

    private function scrub(?string $text): ?string
    {
        return $text !== null && config('telescope-lens.privacy.redact_alerts', true)
            ? app(Redactor::class)->mask($text)
            : $text;
    }

    /**
     * Why a delivery failed, safe to keep (the alert history, the log) and to show: an HTTP
     * client's error names the URL it called, and a webhook's URL is its secret. Every URL is cut
     * down to its scheme and host (no credentials, path or query), and the rest is masked like any text that leaves the server.
     */
    private function failure(\Throwable $e): string
    {
        $message = preg_replace('~\b(https?://)(?:[^/\s@]+@)?([^/\s?#)]+)[^\s)]*~i', '$1$2', $e->getMessage()) ?? '';

        return (string) $this->scrub($message);
    }

    public function issueUrl(int $issueId): string
    {
        $prefix = trim((string) config('telescope-lens.route.prefix', 'telescope-lens'), '/');

        return url($prefix) . '?view=issues&issue=' . $issueId;
    }

    private function mailer(array $channel = []): \Illuminate\Contracts\Mail\Mailer
    {
        $mailer = $channel['mailer'] ?? config('telescope-lens.alerts.mail.mailer');

        return $mailer ? Mail::mailer($mailer) : Mail::mailer();
    }

    private function post(string $url, array $body): void
    {
        Http::timeout($this->timeout())
            ->connectTimeout($this->timeout())
            ->asJson()
            ->post($url, $body)
            ->throw();
    }

    private function sendWebhook(array $payload, array $channel): void
    {
        $body    = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $headers = ['User-Agent' => 'telescope-lens'];

        if ($secret = ($channel['secret'] ?? null)) {
            // Stripe-style: the timestamp is part of what is signed, so a receiver can refuse
            // a captured request that is replayed later.
            $timestamp = now()->getTimestamp();
            $headers['X-Telescope-Lens-Signature'] = self::signature((string) $body, (string) $secret, $timestamp);
        }

        Http::timeout($this->timeout())
            ->connectTimeout($this->timeout())
            ->withHeaders($headers)
            ->withBody((string) $body, 'application/json')
            ->post((string) $channel['url'])
            ->throw();
    }

    private function pagerDutyUrl(array $channel): string
    {
        return (string) ($channel['url'] ?? 'https://events.pagerduty.com/v2/enqueue');
    }

    /** PagerDuty Events API v2. One incident per issue: later alerts for it update the same one. */
    public function pagerDutyEvent(array $payload, array $channel): array
    {
        $issue = $payload['issue'];

        return [
            'routing_key'  => $channel['routing_key'],
            'event_action' => 'trigger',
            'dedup_key'    => 'telescope-lens:' . ($payload['app'] ?? '') . ':' . $issue['id'],
            'payload'      => [
                'summary'   => mb_substr("{$payload['headline']}: {$issue['short_class']}: {$issue['message']}", 0, 1024),
                'source'    => $payload['app'] . ' (' . $payload['environment'] . ')',
                'severity'  => $channel['severity'] ?? (in_array($issue['level'] ?? 'error', ['fatal', 'critical', 'alert', 'emergency'], true) ? 'critical' : 'error'),
                'component' => $issue['culprit'] ?? null,
                'class'     => $issue['exception_class'],
                'custom_details' => array_filter([
                    'occurrences'    => $issue['occurrences'],
                    'users_affected' => $issue['users_affected'],
                    'where'          => $issue['file'] ? $issue['file'] . ($issue['line'] ? ':' . $issue['line'] : '') : null,
                    'release'        => $issue['last_release'],
                    'rule'           => $payload['rule'] ?? null,
                ], fn ($v) => $v !== null),
            ],
            'links' => [['href' => $payload['url'], 'text' => 'Open issue']],
        ];
    }

    /** Microsoft Teams (Workflows / incoming webhook): an Adaptive Card. */
    public function teamsMessage(array $payload): array
    {
        $issue = $payload['issue'];

        return $this->adaptiveCard(
            "{$payload['headline']} · {$payload['app']} ({$payload['environment']})",
            $issue['exception_class'] . "\n\n" . (trim((string) $issue['message']) !== '' ? mb_substr((string) $issue['message'], 0, 500) : '(no message)'),
            $this->facts($issue),
            $payload['url'],
            'Open issue',
        );
    }

    /** Discord webhook: one embed, mentions switched off (an exception message is not trusted text). */
    public function discordMessage(array $payload): array
    {
        $issue = $payload['issue'];
        $color = match ($payload['reason']) {
            AlertDispatcher::REASON_REGRESSION => 0xE67E22,
            AlertDispatcher::REASON_SPIKE      => 0xE74C3C,
            default                            => 0x6366F1,
        };

        return [
            'content' => null,
            'embeds'  => [[
                'title'       => mb_substr("{$payload['headline']} · {$payload['app']} ({$payload['environment']})", 0, 256),
                'description' => mb_substr('**' . $issue['exception_class'] . "**\n" . ($issue['message'] ?: '(no message)'), 0, 4000),
                'url'         => $payload['url'],
                'color'       => $color,
                'fields'      => array_map(fn ($f) => ['name' => $f['title'], 'value' => mb_substr($f['value'], 0, 1024), 'inline' => true], $this->facts($issue)),
            ]],
            'allowed_mentions' => ['parse' => []],
        ];
    }

    /** @return list<array{title: string, value: string}> */
    private function facts(array $issue): array
    {
        return array_values(array_filter([
            ['title' => 'Occurrences', 'value' => number_format($issue['occurrences']) . ' · ' . number_format($issue['users_affected']) . ' user(s)'],
            ! empty($issue['culprit']) ? ['title' => 'While', 'value' => (string) $issue['culprit']] : null,
            ! empty($issue['file']) ? ['title' => 'Where', 'value' => $issue['file'] . ($issue['line'] ? ':' . $issue['line'] : '')] : null,
            ! empty($issue['last_release']) ? ['title' => 'Release', 'value' => (string) $issue['last_release']] : null,
        ]));
    }

    private function adaptiveCard(string $title, string $text, array $facts, string $url, string $action): array
    {
        $body = [
            ['type' => 'TextBlock', 'text' => mb_substr($title, 0, 200), 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true],
            ['type' => 'TextBlock', 'text' => mb_substr($text, 0, 2000), 'wrap' => true],
        ];
        if ($facts !== []) {
            $body[] = ['type' => 'FactSet', 'facts' => $facts];
        }

        return [
            'type'        => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'content'     => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type'    => 'AdaptiveCard',
                    'version' => '1.4',
                    'body'    => $body,
                    'actions' => [['type' => 'Action.OpenUrl', 'title' => $action, 'url' => $url]],
                ],
            ]],
        ];
    }

    private function slackEscape(string $s): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $s);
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
