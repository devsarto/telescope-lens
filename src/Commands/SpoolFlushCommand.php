<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Transport\Spool;
use DevSarto\TelescopeLens\Services\Transport\SpoolFlusher;
use DevSarto\TelescopeLens\Services\Transport\DeferredTransport;
use DevSarto\TelescopeLens\Services\Transport\HttpTransport;
use Illuminate\Console\Command;

class SpoolFlushCommand extends Command
{
    protected $signature = 'telescope-lens:spool:flush {--limit=500 : Events to deliver in this run}';

    protected $description = 'Deliver events that were kept on disk while the database or the monitor was unreachable';

    public function handle(SpoolFlusher $flusher, Spool $spool): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $failed = false;
        $pending = $spool->forwarded();
        if (DeferredTransport::forwarding() && ! $pending->isEmpty()) {
            $remote = (new SpoolFlusher($pending))->flush($limit, 50, app(HttpTransport::class));
            $this->line("Monitor summaries delivered {$remote['delivered']}, still waiting {$remote['remaining']}, pruned {$remote['pruned']}.");
            $failed = $remote['remaining'] > 0 && $remote['delivered'] === 0;
        }

        if ($spool->isEmpty()) {
            $this->line('Nothing is waiting in ' . $spool->path());
        } else {
            $result = $flusher->flush($limit);
            $this->line("Delivered {$result['delivered']}, still waiting {$result['remaining']}, too old and removed {$result['pruned']}.");
            if ($result['set_aside'] > 0) {
                $this->warn("Set aside {$result['set_aside']} event(s) captured for this application's own database; agent mode does not send them. They stay in {$spool->held()->path()} and expire after " . (int) config('telescope-lens.spool.max_age_hours', 72) . ' hours.');
            }
            $failed = $failed || ($result['remaining'] > 0 && $result['delivered'] === 0);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
