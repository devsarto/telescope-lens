<?php

namespace DevSarto\TelescopeLens\Services\Alerts;

/**
 * Who hears about what.
 *
 * Without `alerts.rules` the package behaves as it always has: new issues,
 * regressions and spikes go to every configured channel. With rules, each one
 * says when it fires, for which issues, and where it goes:
 *
 *     'rules' => [
 *         ['name' => 'new-in-prod', 'when' => 'new', 'environment' => 'production', 'channels' => ['slack']],
 *         ['name' => 'payments',    'when' => 'new', 'class' => 'App\Exceptions\Payment*', 'channels' => ['oncall']],
 *         ['name' => 'many-users',  'when' => 'users', 'threshold' => 25, 'channels' => ['oncall']],
 *         ['name' => 'stale',       'when' => 'unresolved_for', 'hours' => 4, 'level' => 'fatal', 'channels' => ['oncall']],
 *         ['name' => 'dead-app',    'when' => 'app_silent', 'channels' => ['oncall']],
 *     ],
 *
 * when:  new · regression · spike (threshold per hour) · users (threshold
 *        affected users) · unresolved_for (hours; evaluated by the scheduler —
 *        this is how escalation is written) · app_silent (monitor mode) ·
 *        cron (a scheduled task failed, did not run, or recovered)
 * filters, all optional: environment, app, level, type, class and culprit
 *        (wildcards with *), handled (true/false), tag (['tenant' => 'acme'])
 * channels: names from AlertChannels; omitted = all
 * throttle_minutes: for spike and regression; new, users and unresolved_for
 *        fire once per issue (unresolved_for once per open spell)
 */
class AlertRules
{
    public const WHEN = ['new', 'regression', 'spike', 'users', 'unresolved_for', 'app_silent', 'cron'];

    public function configured(): bool
    {
        return $this->all() !== [];
    }

    /** @return list<array{name: string, when: string, threshold: int, hours: int, throttle_minutes: int, channels: ?list<string>}&array<string, mixed>> */
    public function all(): array
    {
        $rules = [];

        foreach ((array) config('telescope-lens.alerts.rules', []) as $i => $rule) {
            if (! is_array($rule) || ! in_array($rule['when'] ?? null, self::WHEN, true)) {
                continue;
            }

            $name = substr(preg_replace('/[^A-Za-z0-9_.-]/', '', (string) ($rule['name'] ?? '')) ?? '', 0, 50) ?: 'rule-' . $i;

            $rules[] = [
                'name'             => $name,
                'when'             => $rule['when'],
                'threshold'        => max(1, (int) ($rule['threshold'] ?? ($rule['when'] === 'spike' ? config('telescope-lens.alerts.spike.threshold', 50) : 1))),
                'hours'            => max(1, (int) ($rule['hours'] ?? 1)),
                'throttle_minutes' => max(0, (int) ($rule['throttle_minutes'] ?? ($rule['when'] === 'spike' ? config('telescope-lens.alerts.throttle_minutes', 30) : 0))),
                'channels'         => isset($rule['channels']) ? array_values((array) $rule['channels']) : null,
            ] + array_intersect_key($rule, array_flip(['environment', 'app', 'level', 'type', 'class', 'culprit', 'handled', 'tag']));
        }

        return $rules;
    }

    /** @return list<array> Rules with this trigger. */
    public function when(string $when): array
    {
        return array_values(array_filter($this->all(), fn ($rule) => $rule['when'] === $when));
    }

    /** Does the issue pass the rule's filters? `$tags` are the triggering event's tags. */
    public function matches(array $rule, object $issue, array $tags = []): bool
    {
        foreach (['environment', 'app', 'level', 'type'] as $field) {
            if (isset($rule[$field]) && ! in_array((string) ($issue->{$field} ?? ''), (array) $rule[$field], true)) {
                return false;
            }
        }

        foreach (['class' => 'exception_class', 'culprit' => 'culprit'] as $field => $column) {
            if (isset($rule[$field]) && ! $this->wildcard((array) $rule[$field], (string) ($issue->{$column} ?? ''))) {
                return false;
            }
        }

        if (isset($rule['handled']) && (bool) ($issue->handled ?? false) !== (bool) $rule['handled']) {
            return false;
        }

        foreach ((array) ($rule['tag'] ?? []) as $key => $value) {
            if (! isset($tags[$key]) || ! in_array((string) $tags[$key], array_map('strval', (array) $value), true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Channels for a notice that is not about an issue: the channels of the rules with this
     * trigger, or every channel when no rule names it.
     *
     * @return list<string>|null  Null = all.
     */
    public function noticeChannels(string $when, ?string $app = null): ?array
    {
        $rules = array_filter($this->when($when), fn ($rule) => ! isset($rule['app']) || $app === null || in_array($app, (array) $rule['app'], true));

        if ($rules === []) {
            return $this->when($when) === [] ? null : [];
        }

        $channels = [];
        foreach ($rules as $rule) {
            if ($rule['channels'] === null) {
                return null;
            }
            array_push($channels, ...$rule['channels']);
        }

        return array_values(array_unique($channels));
    }

    private function wildcard(array $patterns, string $value): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch((string) $pattern, $value, FNM_NOESCAPE)) {
                return true;
            }
        }

        return false;
    }
}
