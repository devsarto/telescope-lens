<?php

namespace DevSarto\TelescopeSarto\Commands;

use Illuminate\Console\Command;
use DevSarto\TelescopeSarto\Contracts\VectorStore;

class PruneCommand extends Command
{
    protected $signature = 'telescope-sarto:prune
                            {--before= : Delete vectors created before this date (YYYY-MM-DD or any strtotime string)}
                            {--keep=   : Keep only the N most recent vectors}
                            {--force   : Skip the confirmation prompt (for scheduled/CI use)}';

    protected $description = 'Prune old vectors from the vector store.';

    public function handle(): int
    {
        $vectorStore = app(VectorStore::class);
        $before = $this->option('before');
        $keep   = $this->option('keep');

        $this->newLine();
        $this->line('<fg=cyan;options=bold>🗑️  Telescope Sarto — Prune Vectors</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->newLine();

        // Interactive mode when no flags given
        if (! $before && ! $keep) {
            $strategy = $this->choice(
                'Prune strategy',
                [
                    'keep'   => 'Keep N most recent — delete everything else',
                    'before' => 'Delete before date — remove entries older than a date',
                    'cancel' => 'Cancel — do nothing',
                ],
                'keep'
            );

            $strategy = $this->normaliseChoice($strategy, ['keep', 'before', 'cancel']);

            if ($strategy === 'cancel') {
                $this->components->info('Prune cancelled.');
                return Command::SUCCESS;
            }

            if ($strategy === 'keep') {
                $keep = (int) $this->ask('How many recent vectors to keep?', 10000);
            } else {
                $before = $this->ask('Delete entries before (e.g. "2024-01-01" or "30 days ago")', '30 days ago');
            }
        }

        // Preview + confirm
        $description = $keep
            ? "keep the {$keep} most recent vectors (delete the rest)"
            : "delete all vectors before \"{$before}\"";

        $this->components->twoColumnDetail('Strategy', $description);
        $this->newLine();

        if (! $this->option('force') && ! $this->confirm('Proceed with prune?', false)) {
            $this->components->info('Prune cancelled.');
            return Command::SUCCESS;
        }

        $this->newLine();
        $deleted = 0;

        $this->components->task('Pruning vectors', function () use ($vectorStore, $keep, $before, &$deleted) {
            if ($keep) {
                $deleted = $vectorStore->pruneKeepRecent((int) $keep);
            } else {
                $deleted = $vectorStore->pruneBefore($before);
            }
        });

        $this->newLine();

        $this->components->table(
            ['Action', 'Count'],
            [['<fg=red>Vectors deleted</>', $deleted]]
        );

        return Command::SUCCESS;
    }

    private function normaliseChoice(string $choice, array $keys): string
    {
        foreach ($keys as $key) {
            if ($choice === $key || str_starts_with($choice, $key)) {
                return $key;
            }
        }
        return $keys[0];
    }
}
