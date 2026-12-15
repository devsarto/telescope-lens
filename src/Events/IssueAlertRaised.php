<?php

namespace DevSarto\TelescopeLens\Events;

/**
 * Fired when an issue becomes alert-worthy: it is new, it came back after
 * being resolved, or it is spiking. Fired whether or not a built-in channel
 * (mail, Slack, webhook) is configured, so applications can route alerts
 * anywhere with a normal event listener.
 *
 * Listeners run inside the request that recorded the exception — queue
 * anything slow.
 */
class IssueAlertRaised
{
    /**
     * @param  string  $reason  One of: new, regression, spike.
     */
    public function __construct(
        public readonly int    $issueId,
        public readonly string $reason,
    ) {}
}
