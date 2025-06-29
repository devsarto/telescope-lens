<?php

namespace ShehabEltawel\TelescopeAI\Commands;

use Illuminate\Console\Command;
use ShehabEltawel\TelescopeAI\Services\QdrantService;

class PruneCommand extends Command
{
    protected $signature = 'telescope-ai:prune {--before=} {--keep=}' ;
    protected $description = 'Prune old vectors from Qdrant by date or keep only N most recent.';

    public function handle(): int
    {
        $qdrant = app(QdrantService::class);
        $before = $this->option('before');
        $keep = $this->option('keep');

        $this->info('Starting prune...');
        $deleted = 0;
        if ($keep) {
            $deleted = $qdrant->pruneKeepRecent((int)$keep);
            $this->info("Kept $keep most recent entries. Pruned $deleted.");
        } elseif ($before) {
            $deleted = $qdrant->pruneBefore($before);
            $this->info("Pruned entries before $before: $deleted");
        } else {
            $this->warn('No prune criteria given. Use --before= or --keep=.');
            return 1;
        }
        $this->info('Prune complete.');
        return 0;
    }
}
