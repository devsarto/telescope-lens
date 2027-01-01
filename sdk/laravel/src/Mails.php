<?php

namespace Lens\Laravel;

use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Channels\MailChannel;

/**
 * One step for each mail that was sent. A queued one is sent in its job. One that could not be sent is an error, and
 * Laravel tells nothing else about it. No address, body or attachment is kept.
 */
final class Mails
{
    private ?float $startedAt = null;

    public function __construct(private readonly Recorder $recorder) {}

    public function start(): void
    {
        $this->startedAt = microtime(true);
    }

    public function finish(MessageSent $event): void
    {
        $ms = (microtime(true) - ($this->startedAt ?? microtime(true))) * 1000;
        $this->startedAt = null;
        $work = $this->recorder->innermost();
        // The mail of a notification is in the step of that notification: a thousand receivers are a thousand mails.
        if ($work !== null && ! Caller::isOneOf([MailChannel::class => true])) {
            $work->step('mail', self::nameOf($event) . ' to ' . Work::receivers(count($event->sent->getEnvelope()->getRecipients())), $ms);
        }
    }

    /** Never its subject: that can hold somebody's name, which masking cannot know. */
    private static function nameOf(MessageSent $event): string
    {
        $class = $event->data['__laravel_mailable'] ?? null;

        return is_string($class) ? Errors::className($class) : 'a mail without a class';
    }
}
