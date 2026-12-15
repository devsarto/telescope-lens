<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Transport\Spool;
use DevSarto\TelescopeLens\Services\Transport\SpoolFlusher;
use Illuminate\Console\Command;

class SpoolFlushCommand extends Command
{
    protected $signature = 'telescope-lens:spool:flush {--limit=500 : Events to deliver in this run}';

    protected $description = 'Deliver events that were kept on disk while the database or the monitor was unreachable';

    public function handle(SpoolFlusher $flusher, Spool $spool): int
    {
        if ($spool->isEmpty()) {
            $this->line('Nothing is waiting in ' . $spool->path());

            return self::SUCCESS;
        }

        $result = $flusher->flush(max(1, (int) $this->option('limit')));

        $this->line("Delivered {$result['delivered']}, still waiting {$result['remaining']}, too old and removed {$result['pruned']}.");

        return $result['remaining'] > 0 && $result['delivered'] === 0 ? self::FAILURE : self::SUCCESS;
    }
}
