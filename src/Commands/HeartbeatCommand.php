<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\ReleaseResolver;
use DevSarto\TelescopeLens\Services\Transport\HttpTransport;
use Illuminate\Console\Command;

class HeartbeatCommand extends Command
{
    protected $signature = 'telescope-lens:heartbeat';

    protected $description = 'Tell the monitor server this application is alive';

    public function handle(HttpTransport $transport, ReleaseResolver $releases): int
    {
        if (config('telescope-lens.mode') !== 'agent' && ! \DevSarto\TelescopeLens\Services\Transport\DeferredTransport::forwarding()) {
            $this->warn('Heartbeats require agent mode or TELESCOPE_LENS_FORWARD_EVENTS=true.');

            return self::SUCCESS;
        }

        if (! HttpTransport::configured()) {
            $this->error('Set TELESCOPE_LENS_MONITOR_URL and TELESCOPE_LENS_MONITOR_TOKEN.');

            return self::FAILURE;
        }

        if (! str_starts_with((string) config('telescope-lens.agent.url'), 'https://') && ! app()->environment('local', 'testing')) {
            $this->error('The monitor requires HTTPS.');
            return self::FAILURE;
        }

        $ok = $transport->heartbeat(['release' => $releases->current(), 'url' => config('app.url')]);

        $ok ? $this->line('Heartbeat accepted by ' . config('telescope-lens.agent.url'))
            : $this->error('The monitor at ' . config('telescope-lens.agent.url') . ' did not accept the heartbeat.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
