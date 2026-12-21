<?php

namespace DevSarto\TelescopeLens\Services\Transport;

use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Telescope\Telescope;

/**
 * Agent mode: sends events to a monitor server.
 *
 * Called at the end of a request, after the response has gone out, with a short
 * timeout. When the monitor does not answer, a circuit breaker stops trying for
 * a minute and events go to the spool, to be delivered by the scheduler.
 */
class HttpTransport implements EventTransport, RefusesEvents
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
        // The flusher sets refused events aside; this guard holds even when a caller does not.
        foreach ($events as $event) {
            if ($this->refuses($event)) {
                return false;
            }
        }

        return $events === [] || $this->post('ingest', ['events' => $events]);
    }

    /** A change to agent mode must never export payloads queued for this application's own database. */
    public function refuses(array $event): bool
    {
        return ($event['_lens_local'] ?? false) || ($event['_lens_forward'] ?? false);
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
            // The call to the monitor is Lens's own: not an entry in Telescope, not a call on Outbound HTTP.
            $ok = PerformanceRecorder::outside(fn () => class_exists(Telescope::class) ? Telescope::withoutRecording($send) : $send());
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
