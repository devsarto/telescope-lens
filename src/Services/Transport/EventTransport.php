<?php

namespace DevSarto\TelescopeLens\Services\Transport;

/**
 * Where a captured event goes: into this application's own issue tables
 * (standalone and monitor modes) or over HTTPS to a monitor server (agent mode).
 */
interface EventTransport
{
    /**
     * Record or send the event now; when that is not possible, keep it in the spool.
     * Never throws.
     *
     * @return bool True when the event was recorded, sent, or spooled for later.
     */
    public function send(array $event): bool;

    /**
     * Deliver events that were waiting in the spool. No fallback: the caller keeps what
     * is not delivered. An event delivered twice is counted once.
     *
     * @param  list<array>  $events
     * @return bool  True when every event was recorded or accepted.
     */
    public function replay(array $events): bool;
}
