<?php

namespace DevSarto\TelescopeLens\Services\Alerts;

/**
 * The places alerts can go, by name.
 *
 * Two ways to configure them, and they add up:
 *
 *   • the simple settings that existed first — `alerts.mail`, `alerts.slack`,
 *     `alerts.webhook` — become channels named "mail", "slack" and "webhook";
 *   • `alerts.channels` names as many more as needed, of any type:
 *
 *       'oncall'  => ['type' => 'pagerduty', 'routing_key' => env('PD_KEY')],
 *       'backend' => ['type' => 'slack', 'webhook_url' => env('SLACK_BACKEND')],
 *       'leads'   => ['type' => 'mail', 'to' => ['cto@acme.com']],
 *
 * A channel without its destination set is left out, so an empty env variable
 * simply switches it off.
 */
class AlertChannels
{
    public const TYPES = ['mail', 'slack', 'webhook', 'teams', 'discord', 'pagerduty', 'jira', 'github'];

    /** Channels that open tickets: used only when a rule names them, never for "every channel". */
    public const TICKET_TYPES = ['jira', 'github'];

    /** @return array<string, array{type: string}&array<string, mixed>> */
    public function all(): array
    {
        $channels = [];

        $mailTo = array_values(array_filter((array) config('telescope-lens.alerts.mail.to', [])));
        if ($mailTo !== []) {
            $channels['mail'] = ['type' => 'mail', 'to' => $mailTo, 'mailer' => config('telescope-lens.alerts.mail.mailer')];
        }
        if ($url = config('telescope-lens.alerts.slack.webhook_url')) {
            $channels['slack'] = ['type' => 'slack', 'webhook_url' => $url];
        }
        if ($url = config('telescope-lens.alerts.webhook.url')) {
            $channels['webhook'] = ['type' => 'webhook', 'url' => $url, 'secret' => config('telescope-lens.alerts.webhook.secret')];
        }

        foreach ((array) config('telescope-lens.alerts.channels', []) as $name => $channel) {
            $name = substr(preg_replace('/[^A-Za-z0-9_.-]/', '', (string) $name) ?? '', 0, 50);
            if ($name === '' || ! is_array($channel) || ! in_array($channel['type'] ?? null, self::TYPES, true)) {
                continue;
            }

            if (($channel['type'] ?? null) === 'mail') {
                $channel['to'] = array_values(array_filter(is_string($channel['to'] ?? null)
                    ? array_map('trim', explode(',', $channel['to']))
                    : (array) ($channel['to'] ?? [])));
            }

            if ($this->hasDestination($channel)) {
                $channels[$name] = $channel;
            }
        }

        return $channels;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->all());
    }

    public function get(string $name): ?array
    {
        return $this->all()[$name] ?? null;
    }

    private function hasDestination(array $channel): bool
    {
        return match ($channel['type']) {
            'mail'      => $channel['to'] !== [],
            'webhook'   => ! empty($channel['url']),
            'pagerduty' => ! empty($channel['routing_key']),
            'jira', 'github' => app(\DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class)->configured($channel['type']),
            default     => ! empty($channel['webhook_url']),
        };
    }
}
