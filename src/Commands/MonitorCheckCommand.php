<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Monitor\AppMonitor;
use Illuminate\Console\Command;

class MonitorCheckCommand extends Command
{
    protected $signature = 'telescope-lens:monitor:check';

    protected $description = 'Monitor mode: find applications that stopped reporting and poll their health URLs';

    public function handle(AppMonitor $monitor): int
    {
        if (config('telescope-lens.mode') !== 'monitor') {
            $this->warn('This command belongs on the monitor server (TELESCOPE_LENS_MODE=monitor).');

            return self::SUCCESS;
        }

        $report = $monitor->check();

        if ($report === []) {
            $this->line('No application has reported yet.');

            return self::SUCCESS;
        }

        $this->table(['Application', 'Environment', 'State', 'Health check'], array_map(fn ($r) => [
            $r['app'], $r['environment'], $r['state'] . ($r['changed'] ? '  (changed)' : ''),
            $r['check_ms'] === null ? '—' : $r['check_ms'] . ' ms',
        ], $report));

        return self::SUCCESS;
    }
}
