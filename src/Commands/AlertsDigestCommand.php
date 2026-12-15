<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use DevSarto\TelescopeLens\Services\Alerts\DigestBuilder;
use Illuminate\Console\Command;

class AlertsDigestCommand extends Command
{
    protected $signature = 'telescope-lens:alerts:digest
        {--period=daily : daily or weekly}
        {--dry-run : Print the digest instead of sending it}';

    protected $description = 'Send a summary of new, returning and loudest issues';

    public function handle(DigestBuilder $builder, AlertSender $sender): int
    {
        $period = $this->option('period') === 'weekly' ? 'weekly' : 'daily';
        $digest = $builder->build($period);

        if ($this->option('dry-run')) {
            $this->line('<options=bold>' . $digest['headline'] . '</>');
            $this->line($digest['text']);

            return self::SUCCESS;
        }

        $channels = config('telescope-lens.alerts.digest.channels');
        $results  = $sender->notice($digest, $channels === null ? null : (array) $channels);

        if ($results === []) {
            $this->warn('No alert channel is configured.');

            return self::FAILURE;
        }

        foreach ($results as $channel => $result) {
            $this->components->twoColumnDetail($channel, $result === true ? '<fg=green>sent</>' : '<fg=red>' . $result . '</>');
        }

        return in_array(true, $results, true) ? self::SUCCESS : self::FAILURE;
    }
}
