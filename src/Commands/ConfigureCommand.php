<?php

namespace DevSarto\TelescopeLens\Commands;

use Illuminate\Console\Command;
use DevSarto\TelescopeLens\Commands\Concerns\HasAiProviderWizard;

class ConfigureCommand extends Command
{
    use HasAiProviderWizard;

    protected $signature = 'telescope-lens:configure
                            {--embedding    : Reconfigure embedding provider only}
                            {--llm          : Reconfigure LLM (query understanding) only}
                            {--vector-store : Reconfigure vector store only}';

    protected $description = 'Reconfigure Telescope Lens AI providers without re-running the full install.';

    public function handle(): int
    {
        $onlyEmbedding   = $this->option('embedding');
        $onlyLlm         = $this->option('llm');
        $onlyVectorStore = $this->option('vector-store');
        $all             = ! $onlyEmbedding && ! $onlyLlm && ! $onlyVectorStore;

        $this->newLine();
        $this->line('<fg=cyan;options=bold>⚙️  Telescope Lens — Configure</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->newLine();

        if ($all) {
            $this->line('<fg=gray>Tip: use --embedding, --llm, or --vector-store to scope the wizard.</>');
            $this->newLine();
        }

        if ($all || $onlyEmbedding) {
            $this->sectionHeader('Embedding Provider', 1, $all ? 3 : 1);
            $this->chooseEmbeddingProvider();
            $this->newLine();
        }

        // A vector store only matters when entries are embedded.
        if ($onlyVectorStore || ($all && $this->chosenEmbeddingProvider !== 'none')) {
            $this->sectionHeader('Vector Store', $all ? 2 : 1, $all ? 3 : 1);
            $this->chooseVectorStore();
            $this->newLine();
        }

        if ($all || $onlyLlm) {
            $this->sectionHeader('LLM — Query Understanding', $all ? 3 : 1, $all ? 3 : 1);
            $this->chooseLlmDriver();
            $this->newLine();
        }

        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->finishWizard();

        $this->newLine();
        $this->components->info('Configuration updated successfully!');
        $this->line('  Run <fg=cyan>php artisan telescope-lens:status</> to verify all connections.');
        $this->newLine();

        return Command::SUCCESS;
    }
}
