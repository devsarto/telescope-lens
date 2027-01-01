<?php

namespace Lens\Laravel;

use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Notification;
use WeakMap;

/**
 * One step for each notification and channel, with how many received it. Who they are is not kept. One without an end
 * was not sent: Laravel 11 does not tell that it failed, and no Laravel before 13 that a listener stopped it.
 */
final class Notifications
{
    /** @var WeakMap<Notification, array{Work, string, float}> Laravel makes a copy for each receiver and channel */
    private WeakMap $sending;

    public function __construct(private readonly Recorder $recorder)
    {
        $this->sending = new WeakMap;
    }

    public function start(NotificationSending $event): void
    {
        $work = $this->recorder->innermost();
        if ($work !== null) {
            $channel = is_string($event->channel) ? $event->channel : ($event->channel->value ?? $event->channel->name);   // Laravel 13 takes an enum
            $what    = Errors::className($event->notification::class) . ' via ' . $channel;
            $work->notification($what);
            $this->sending[$event->notification] = [$work, $what, microtime(true)];
        }
    }

    /** A channel can say that it failed and go on. Then Laravel says that it was sent, which is too late here. */
    public function finish(NotificationSent|NotificationFailed $event): void
    {
        [$work, $what, $startedAt] = $this->sending[$event->notification] ?? [null, '', 0.0];
        unset($this->sending[$event->notification]);
        $work?->notified($what, $event instanceof NotificationFailed, (microtime(true) - $startedAt) * 1000);
    }
}
