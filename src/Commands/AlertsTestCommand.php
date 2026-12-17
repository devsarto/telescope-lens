<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Alerts\AlertDispatcher;
use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use Illuminate\Console\Command;

class AlertsTestCommand extends Command
{
    protected $signature = 'telescope-lens:alerts:test
                            {--channel=* : Only test these channels (mail, slack, webhook)}';

    protected $description = 'Send a sample issue alert to every configured channel and report what happened.';

    public function handle(AlertDispatcher $dispatcher, AlertSender $sender): int
    {
        $configured = $dispatcher->channels();
        $requested  = array_filter((array) $this->option('channel'));

        if ($configured === []) {
            $this->components->error('No alert channel is configured.');
            $this->line('  Set at least one of these in .env, then run this command again:');
            $this->line('    <fg=cyan>TELESCOPE_LENS_ALERT_MAIL_TO</>=oncall@example.com,team@example.com');
            $this->line('    <fg=cyan>TELESCOPE_LENS_ALERT_SLACK_WEBHOOK</>=https://hooks.slack.com/services/…');
            $this->line('    <fg=cyan>TELESCOPE_LENS_ALERT_WEBHOOK_URL</>=https://example.com/hooks/telescope-lens');

            return self::FAILURE;
        }

        if ($unknown = array_diff($requested, $configured)) {
            $this->components->warn('Not configured, skipped: ' . implode(', ', $unknown));
        }

        if (! \DevSarto\TelescopeLens\TelescopeLens::dashboardEnabled()) {
            $this->components->warn('The dashboard routes are off in this environment, so the "Open issue" link in alerts will not open. Set TELESCOPE_LENS_ROUTE_PRODUCTION=true.');
        }

        if (! config('telescope-lens.alerts.enabled', true)) {
            $this->components->warn('Alerts are disabled (TELESCOPE_LENS_ALERTS=false). Sending the test anyway.');
        }

        // A sample issue that exists only in this message — nothing is written to the database.
        $issue = (object) [
            'id'              => 0,
            'status'          => 'unresolved',
            'environment'     => app()->environment(),
            'exception_class' => 'App\\Exceptions\\TelescopeLensTestAlert',
            'message'         => 'This is a test alert from Telescope Lens. If you can read it, this channel works.',
            'file'            => 'app/Services/Example.php',
            'line'            => 42,
            'culprit'         => 'artisan telescope-lens:alerts:test',
            'occurrences'     => 1,
            'users_affected'  => 0,
            'first_seen_at'   => now()->toDateTimeString(),
            'last_seen_at'    => now()->toDateTimeString(),
            'last_release'    => null,
            'regressions'     => 0,
        ];

        $results = $sender->send($issue, AlertDispatcher::REASON_TEST, $requested ?: null);
        $failed  = 0;

        foreach ($results as $channel => $result) {
            if ($result === true) {
                $this->components->twoColumnDetail($channel, '<fg=green>✓ sent</>');
            } else {
                $failed++;
                $this->components->twoColumnDetail($channel, '<fg=red>✗ failed</>');
                $this->line('    <fg=gray>' . $result . '</>');
            }
        }

        if ($results === []) {
            $this->components->error('None of the requested channels is configured.');

            return self::FAILURE;
        }

        $this->newLine();
        if (isset($results['mail']) && $results['mail'] === true) {
            $this->line('  <fg=gray>Mail was handed to the "' . (config('telescope-lens.alerts.mail.mailer') ?: config('mail.default')) . '" mailer. Check the inbox to confirm delivery.</>');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
