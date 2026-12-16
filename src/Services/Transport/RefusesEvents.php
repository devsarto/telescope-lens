<?php

namespace DevSarto\TelescopeLens\Services\Transport;

/**
 * A transport that must never deliver some events, however often it is asked: an agent
 * does not export what was captured for this application's own database. The flusher
 * sets such events aside instead of letting them block everything spooled after them.
 */
interface RefusesEvents
{
    public function refuses(array $event): bool;
}
