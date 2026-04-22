<?php

namespace DevSarto\TelescopeSarto\Commands;

use Illuminate\Console\Command;
use DevSarto\TelescopeSarto\Commands\Concerns\HasAiProviderWizard;

class ConfigureCommand extends Command
{
    use HasAiProviderWizard;

    protected $signature = 'telescope-sarto:configure
                            {--embedding    : Reconfigure embedding provider only}
                            {--llm          : Reconfigure LLM (query understanding) only}
                            {--vector-store : Reconfigure vector store only}';

    protected $description = 'Reconfigure Telescope Sarto AI providers without re-running the full install.';

    public function handle(): int
    {
        $onlyEmbedding   = $this->option('embedding');
        $onlyLlm         = $this->option('llm');
        $onlyVectorStore = $this->option('vector-store');
        $all             = ! $onlyEmbedding && ! $onlyLlm && ! $onlyVectorStore;

        $this->newLine();
        $this->line('<fg=cyan;options=bold>⚙️  Telescope Sarto — Configure</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->newLine();

        if ($all) {
            $this->line('<fg=gray>Tip: use --embedding, --llm, or --vector-store to scope the wizard.</>');
            $this->newLine();
        }

        if ($all || $onlyVectorStore) {
            $this->sectionHeader('Vector Store', 1, $all ? 3 : 1);
            $this->chooseVectorStore();
            $this->newLine();
        }

        if ($all || $onlyEmbedding) {
            $this->sectionHeader('Embedding Provider', $all ? 2 : 1, $all ? 3 : 1);
            $this->chooseEmbeddingProvider();
            $this->newLine();
        }

        if ($all || $onlyLlm) {
            $this->sectionHeader('LLM — Query Understanding', $all ? 3 : 1, $all ? 3 : 1);
            $this->chooseLlmDriver();
            $this->newLine();
        }

        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->writeEnv();

        $this->newLine();
        $this->components->info('Configuration updated successfully!');
        $this->line('  Run <fg=cyan>php artisan telescope-sarto:status</> to verify all connections.');
        $this->newLine();

        return Command::SUCCESS;
    }
}
