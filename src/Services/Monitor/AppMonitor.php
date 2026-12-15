<?php

namespace DevSarto\TelescopeLens\Services\Monitor;

use DevSarto\TelescopeLens\Jobs\SendAlertNoticeJob;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\Http;

/**
 * Watches the applications that report to this monitor.
 *
 *   up      heartbeats arrive, and the health URL (when one is set) answers
 *   silent  no heartbeat for `monitor.silent_after_minutes`: the application,
 *           its scheduler or its server has stopped
 *   down    the health URL does not answer
 *
 * A change of state sends one notice through the alert channels.
 */
class AppMonitor
{
    use UsesTelescopeDatabase;

    public function __construct(private readonly AppRegistry $registry) {}

    /** An application said it is alive (or sent events, which says the same). */
    public function seen(string $app, string $environment, array $details = [], bool $heartbeat = true): void
    {
        $now   = now()->toDateTimeString();
        $table = fn () => $this->telescopeQuery('telescope_lens_apps')->where('app', $app)->where('environment', $environment);

        $this->telescopeQuery('telescope_lens_apps')->insertOrIgnore([
            'app' => $app, 'environment' => $environment, 'first_seen_at' => $now, 'state' => 'up', 'state_changed_at' => $now,
        ]);

        $row    = $table()->first();
        $update = array_filter([
            'release' => isset($details['release']) ? mb_substr((string) $details['release'], 0, 100) : null,
            'url'     => isset($details['url']) ? mb_substr((string) $details['url'], 0, 500) : null,
        ], fn ($v) => $v !== null && $v !== '');

        $update[$heartbeat ? 'last_heartbeat_at' : 'last_event_at'] = $now;

        if ($heartbeat && $row && $row->state === 'silent') {
            $update += ['state' => 'up', 'state_changed_at' => $now];
            $this->notify($app, 'app.recovered', "{$app} is reporting again", "{$app} ({$environment}) sent a heartbeat after being silent since {$row->state_changed_at}.");
        }

        $table()->update($update);
    }

    /**
     * Looks at every known application: marks the ones that went silent and polls health URLs.
     *
     * @return list<array{app: string, environment: string, state: string, changed: bool, check_ms: ?int}>
     */
    public function check(): array
    {
        $silentAfter = max(1, (int) config('telescope-lens.monitor.silent_after_minutes', 5));
        $configured  = $this->registry->all();
        $report      = [];

        // A health URL can be watched before the application has ever reported.
        foreach ($configured as $name => $app) {
            if ($app['health_url'] && ! $this->telescopeQuery('telescope_lens_apps')->where('app', $name)->exists()) {
                $this->telescopeQuery('telescope_lens_apps')->insertOrIgnore([
                    'app' => $name, 'environment' => 'production', 'first_seen_at' => now()->toDateTimeString(),
                    'state' => 'up', 'state_changed_at' => now()->toDateTimeString(),
                ]);
            }
        }

        foreach ($this->telescopeQuery('telescope_lens_apps')->orderBy('app')->get() as $row) {
            $state   = $row->state;
            $update  = [];
            $checkMs = null;
            $label   = "{$row->app} ({$row->environment})";

            $healthUrl = $configured[$row->app]['health_url'] ?? null;
            if ($healthUrl) {
                [$ok, $checkMs, $error] = $this->probe($healthUrl);
                $update += [
                    'last_check_at'    => now()->toDateTimeString(),
                    'last_check_ok'    => $ok,
                    'last_check_ms'    => $checkMs,
                    'last_check_error' => $error,
                ];

                // Two failures in a row before calling it down: one slow answer is not an outage.
                if (! $ok && $row->last_check_ok !== null && ! $row->last_check_ok && $state !== 'down') {
                    $state = 'down';
                    $this->notify($row->app, 'app.down', "{$row->app} is not answering", "{$label} failed its health check at {$healthUrl}: {$error}.");
                } elseif ($ok && $state === 'down') {
                    $state = 'up';
                    $this->notify($row->app, 'app.recovered', "{$row->app} is answering again", "{$label} passed its health check ({$checkMs} ms) after being down since {$row->state_changed_at}.");
                }
            }

            if ($state === 'up' && $row->last_heartbeat_at !== null
                && $row->last_heartbeat_at < now()->subMinutes($silentAfter)->toDateTimeString()) {
                $state = 'silent';
                $this->notify($row->app, 'app.silent', "{$row->app} stopped reporting", "{$label} has sent no heartbeat since {$row->last_heartbeat_at}. The application, its scheduler or its server may be down.");
            }

            if ($state !== $row->state) {
                $update += ['state' => $state, 'state_changed_at' => now()->toDateTimeString()];
            }

            if ($update !== []) {
                $this->telescopeQuery('telescope_lens_apps')
                    ->where('app', $row->app)->where('environment', $row->environment)->update($update);
            }

            $report[] = ['app' => $row->app, 'environment' => $row->environment, 'state' => $state, 'changed' => $state !== $row->state, 'check_ms' => $checkMs];
        }

        return $report;
    }

    /** @return list<object> */
    public function apps(): array
    {
        return $this->telescopeQuery('telescope_lens_apps')->orderBy('app')->orderBy('environment')->get()->all();
    }

    /** @return array{0: bool, 1: ?int, 2: ?string} */
    private function probe(string $url): array
    {
        $started = microtime(true);

        try {
            $response = Http::timeout(max(1, (int) config('telescope-lens.monitor.check_timeout', 5)))
                ->connectTimeout(3)->withHeaders(['User-Agent' => 'TelescopeLens-Monitor'])->get($url);
            $ms = (int) round((microtime(true) - $started) * 1000);

            return $response->successful() ? [true, $ms, null] : [false, $ms, 'HTTP ' . $response->status()];
        } catch (\Throwable $e) {
            return [false, (int) round((microtime(true) - $started) * 1000), mb_substr($e->getMessage(), 0, 250)];
        }
    }

    private function notify(string $app, string $event, string $headline, string $text): void
    {
        try {
            $channels = app(\DevSarto\TelescopeLens\Services\Alerts\AlertRules::class)->noticeChannels('app_silent', $app);
            if ($channels === []) {
                return;   // rules exist and none of them wants to hear about this application
            }
            SendAlertNoticeJob::dispatch(['event' => $event, 'headline' => $headline, 'text' => $text, 'key' => $app], $channels);
        } catch (\Throwable) {
            // The state is recorded either way; the dashboard shows it.
        }
    }
}
