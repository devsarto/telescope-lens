<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\ReleaseResolver;
use DevSarto\TelescopeLens\Services\Transport\HttpTransport;
use Illuminate\Console\Command;

class HeartbeatCommand extends Command
{
    protected $signature = 'telescope-lens:heartbeat';

    protected $description = 'Agent mode: tell the monitor server this application is alive';

    public function handle(HttpTransport $transport, ReleaseResolver $releases): int
    {
        if (config('telescope-lens.mode') !== 'agent') {
            $this->warn('Heartbeats are sent in agent mode only (TELESCOPE_LENS_MODE=agent).');

            return self::SUCCESS;
        }

        if (! HttpTransport::configured()) {
            $this->error('Set TELESCOPE_LENS_MONITOR_URL and TELESCOPE_LENS_MONITOR_TOKEN.');

            return self::FAILURE;
        }

        $ok = $transport->heartbeat(['release' => $releases->current(), 'url' => config('app.url')]);

        $ok ? $this->line('Heartbeat accepted by ' . config('telescope-lens.agent.url'))
            : $this->error('The monitor at ' . config('telescope-lens.agent.url') . ' did not accept the heartbeat.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
