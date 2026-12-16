<?php

namespace DevSarto\TelescopeLens\Services\Transport;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Agent mode: sends events to a monitor server.
 *
 * Called at the end of a request, after the response has gone out, with a short
 * timeout. When the monitor does not answer, a circuit breaker stops trying for
 * a minute and events go to the spool, to be delivered by the scheduler.
 */
class HttpTransport implements EventTransport
{
    private const BREAKER = 'telescope-lens:agent:monitor-down';

    public function __construct(private readonly Spool $spool) {}

    public function send(array $event): bool
    {
        if (! $this->circuitOpen() && $this->post('ingest', ['events' => [$event]])) {
            return true;
        }

        return (bool) config('telescope-lens.spool.enabled', true) && $this->spool->write($event);
    }

    public function replay(array $events): bool
    {
        // A change to agent mode must never export previously queued local payloads.
        foreach ($events as $event) {
            if (($event['_lens_local'] ?? false) || ($event['_lens_forward'] ?? false)) {
                return false;
            }
        }

        return $events === [] || $this->post('ingest', ['events' => $events]);
    }

    /** "This application is alive." Sent every minute by the scheduler. */
    public function heartbeat(array $payload): bool
    {
        return $this->post('heartbeat', $payload);
    }

    public static function configured(): bool
    {
        return trim((string) config('telescope-lens.agent.url')) !== '' && trim((string) config('telescope-lens.agent.token')) !== '';
    }

    private function post(string $path, array $payload): bool
    {
        if (! static::configured() || (! app()->environment('local', 'testing')
            && (! str_starts_with((string) config('telescope-lens.agent.url'), 'https://')
                || ! config('telescope-lens.agent.verify_tls', true)))) {
            return false;
        }

        $send = function () use ($path, $payload) {
            $timeout = max(1, (int) config('telescope-lens.agent.timeout', 2));

            return Http::timeout($timeout)
                ->connectTimeout(min($timeout, 2))
                ->withToken((string) config('telescope-lens.agent.token'))
                ->withOptions(['verify' => (bool) config('telescope-lens.agent.verify_tls', true)])
                ->withoutRedirecting()
                ->acceptJson()
                ->post(rtrim((string) config('telescope-lens.agent.url'), '/') . '/' . $path, $payload + [
                    'app'         => (string) config('telescope-lens.app_name'),
                    'environment' => (string) app()->environment(),
                ])
                ->successful();
        };

        try {
            // The call to the monitor is not something to show up in Telescope itself.
            $ok = class_exists(\Laravel\Telescope\Telescope::class)
                ? \Laravel\Telescope\Telescope::withoutRecording($send)
                : $send();
        } catch (\Throwable) {
            $ok = false;
        }

        $this->remember($ok);

        return (bool) $ok;
    }

    public function circuitOpen(): bool
    {
        try {
            return (bool) Cache::get(self::BREAKER, false);
        } catch (\Throwable) {
            return false;
        }
    }

    private function remember(bool $ok): void
    {
        try {
            $ok ? Cache::forget(self::BREAKER) : Cache::put(self::BREAKER, true, 60);
        } catch (\Throwable) {
            // Without a cache every event tries the network; the timeout still bounds it.
        }
    }
}
