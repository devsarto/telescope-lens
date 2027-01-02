<?php

namespace Lens\Laravel;

use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Channels\MailChannel;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * One step for each mail that was sent. A queued one is sent in its job. One that could not be sent is an error, and
 * Laravel tells nothing else about it. No address,
 * body or attachment is kept, unless the application has chosen "mails" in LENS_SEND.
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
            $work->step('mail', self::nameOf($event) . ' to ' . Work::receivers(count($event->sent->getEnvelope()->getRecipients())), $ms,
                $this->recorder->more->has('mails') ? self::content($event->message) : []);
        }
    }

    private static function content(Email $mail): array
    {
        $addresses = static fn (array $list): array => array_map(static fn (Address $one): string => $one->toString(), $list);
        $body      = $mail->getHtmlBody() ?? $mail->getTextBody();

        return More::values(array_filter(['subject' => $mail->getSubject(), 'from' => $addresses($mail->getFrom()), 'to' => $addresses($mail->getTo()), 'cc' => $addresses($mail->getCc()),
            'bcc' => $addresses($mail->getBcc()), 'html' => is_string($body) ? $body : null]));
    }

    /** Never its subject: that can hold somebody's name, which masking cannot know. */
    private static function nameOf(MessageSent $event): string
    {
        $class = $event->data['__laravel_mailable'] ?? null;

        return is_string($class) ? Errors::className($class) : 'a mail without a class';
    }
}
