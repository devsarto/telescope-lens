<?php

namespace DevSarto\TelescopeLens\Mail;

use Illuminate\Mail\Mailable;

/**
 * Issue alert e-mail. Rendered with plain Blade views (not Markdown mail), so
 * every piece of exception text goes through `{{ }}` escaping.
 */
class IssueAlertMail extends Mailable
{
    /** @param array $payload See AlertSender::payload(). */
    public function __construct(public array $payload) {}

    public function build(): static
    {
        $issue   = $this->payload['issue'];
        $message = trim(preg_replace('/\s+/', ' ', (string) $issue['message']) ?? '');
        $subject = sprintf(
            '[%s · %s] %s: %s%s',
            $this->payload['app'],
            $this->payload['environment'],
            $this->payload['headline'],
            $issue['short_class'],
            $message !== '' ? ' — ' . mb_substr($message, 0, 80) : '',
        );

        return $this->subject($subject)
            ->view('telescope-lens::mail.issue-alert')
            ->text('telescope-lens::mail.issue-alert-text')
            ->with(['payload' => $this->payload, 'issue' => $issue]);
    }
}
