<?php

namespace DevSarto\TelescopeLens\Services\Transport;

use DevSarto\TelescopeLens\Support\LensLog;
use DevSarto\TelescopeLens\Jobs\DeliverEventJob;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventFilter;
use DevSarto\TelescopeLens\TelescopeLens;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Laravel\Telescope\Telescope;

/** Only enqueue or spool in the caller. Workers and spool:flush perform destination I/O. */
final class DeferredTransport implements EventTransport, RefusesEvents
{
    public function __construct(
        private readonly LocalTransport $local,
        private readonly HttpTransport $remote,
        private readonly Spool $spool,
        private readonly EventFilter $filter,
    ) {}

    public static function forwarding(): bool
    {
        return TelescopeLens::mode() === 'standalone' && config('telescope-lens.forward_events', false);
    }

    public static function enabled(): bool
    {
        return self::forwarding() || config('telescope-lens.async_events', false);
    }

    public static function connection(): string
    {
        return config('telescope-lens.queue.connection') ?: config('queue.default', 'sync');
    }

    public static function queued(): bool
    {
        $driver = config('queue.connections.'.self::connection().'.driver');

        return in_array($driver, ['redis', 'database', 'sqs', 'beanstalkd'], true);
    }

    public function send(array $event): bool
    {
        $event['id'] = ($event['id'] ?? '') ?: (string) Str::uuid();
        $event['_lens_local'] = TelescopeLens::mode() !== 'agent';
        $event['_lens_forward'] = self::forwarding();

        if (self::queued()) {
            try {
                Telescope::withoutRecording(fn () => Bus::dispatch(new DeliverEventJob($event)));

                return true;
            } catch (\Throwable) {
                // A failed queue must not force a network call in the application.
            }
        }

        return $this->buffer($event);
    }

    public function buffer(array $event): bool
    {
        if (config('telescope-lens.spool.enabled', true) && $this->spool->write($event)) {
            return true;
        }

        try {
            LensLog::warning('event delivery and spooling failed');
        } catch (\Throwable) {
        }

        return false;
    }

    /** Only an agent refuses events: everything else records them locally first. */
    public function refuses(array $event): bool
    {
        return TelescopeLens::mode() === 'agent' && $this->remote->refuses($event);
    }

    public function replay(array $events): bool
    {
        return $this->deliver($events, true);
    }

    public function deliver(array $events, bool $probe = false): bool
    {
        if (TelescopeLens::mode() === 'agent') {
            return ($probe || ! $this->remote->circuitOpen()) && $this->remote->replay($events);
        }

        // Both destinations deduplicate by event ID. A remote outage cannot undo local capture.
        $recorded = $this->local->replay($events);
        if (! self::forwarding()) {
            return $recorded;
        }

        $outgoing = [];
        foreach ($events as $event) {
            if (! ($event['_lens_forward'] ?? false)) {
                continue;
            }
            // Forward an issue summary only. Raw entries, source and request context stay local.
            $outgoing[] = $this->filter->scrub(array_intersect_key($event, array_flip([
                'id', 'class', 'fingerprint', 'message', 'type', 'level', 'handled',
                'occurred_at', 'environment', 'release',
            ])), true);
        }

        if (! $outgoing || (! $this->remote->circuitOpen() && $this->remote->replay($outgoing))) {
            return $recorded;
        }
        if (! $recorded) {
            // Retry the original event while its local copy is still pending.
            return false;
        }

        $pending = $this->spool->forwarded();
        foreach ($outgoing as $summary) {
            if (! config('telescope-lens.spool.enabled', true) || ! $pending->write($summary)) {
                // A full remote spool must never hold up unrelated local issues.
                try {
                    LensLog::warning('monitor summary dropped');
                } catch (\Throwable) {
                }
                break;
            }
        }

        return true;
    }
}
