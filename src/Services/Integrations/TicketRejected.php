<?php

namespace DevSarto\TelescopeLens\Services\Integrations;

/** The tracker explicitly declined the write, so a later attempt is safe. */
final class TicketRejected extends \RuntimeException {}
