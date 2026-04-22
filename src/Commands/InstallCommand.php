<?php

namespace DevSarto\TelescopeSarto\Commands;

use Illuminate\Console\Command;
use DevSarto\TelescopeSarto\Commands\Concerns\HasAiProviderWizard;

class InstallCommand extends Command
{
    use HasAiProviderWizard;

    protected $signature = 'telescope-sarto:install
                            {--force : Overwrite existing config/views}
                            {--quick : Skip wizard and use all defaults (for CI/CD)}';

    protected $description = 'Install Telescope Sarto — publish config, run migrations, and configure AI providers.';

    public function handle(): int
    {
        $this->newLine();
        $this->line('<fg=cyan;options=bold>🧠  Telescope Sarto — Install Wizard</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->newLine();

        $quick = $this->option('quick');

        // ── Step 1: Publish config ──────────────────────────────────────────
        $this->sectionHeader('Publish Config', 1, 7);
        $this->components->task('Publishing telescope-sarto config', function () {
            $this->callSilently('vendor:publish', [
                '--tag'   => 'telescope-sarto-config',
                '--force' => $this->option('force'),
            ]);
        });

        // ── Step 2: Telescope UI injection ─────────────────────────────────
        $this->newLine();
        $this->sectionHeader('Telescope UI Integration', 2, 7);
        $injectUi = $quick || $this->confirm('Inject AI search into the default Telescope UI?', true);
        if ($injectUi) {
            $this->components->task('Publishing Telescope layout override', function () {
                $this->callSilently('vendor:publish', [
                    '--tag'   => 'telescope-sarto-telescope-views',
                    '--force' => $this->option('force'),
                ]);
            });
        }

        // ── Step 3: Database migration ──────────────────────────────────────
        $this->newLine();
        $this->sectionHeader('Database Migration', 3, 7);
        $runMigrations = $quick || $this->confirm('Run database migrations?', true);
        if ($runMigrations) {
            $this->components->task('Running migrations', function () {
                $this->callSilently('migrate');
            });
        }

        // ── Step 4: Vector store ────────────────────────────────────────────
        $this->newLine();
        $this->sectionHeader('Vector Store', 4, 7);
        if ($quick) {
            $vectorStore                              = 'qdrant';
            $this->envWrites['TELESCOPE_VECTOR_STORE'] = 'qdrant';
            $this->components->twoColumnDetail('Vector store', '<fg=green>qdrant (default)</>');
        } else {
            $vectorStore = $this->chooseVectorStore();
        }

        // ── Step 5: Embedding provider ──────────────────────────────────────
        $this->newLine();
        $this->sectionHeader('Embedding Provider', 5, 7);
        if ($quick) {
            $this->envWrites['TELESCOPE_AI_EMBEDDING_PROVIDER'] = 'huggingface';
            $this->envWrites['TELESCOPE_AI_EMBED_MODEL']        = 'BAAI/bge-small-en-v1.5';
            $this->components->twoColumnDetail('Embedding', '<fg=green>huggingface / BAAI/bge-small-en-v1.5 (default)</>');
        } else {
            $this->chooseEmbeddingProvider();
        }

        // ── Step 6: LLM ─────────────────────────────────────────────────────
        $this->newLine();
        $this->sectionHeader('LLM — Query Understanding', 6, 7);
        if ($quick) {
            $this->envWrites['TELESCOPE_AI_LLM_DRIVER']       = 'openai';
            $this->envWrites['TELESCOPE_AI_QUERY_PROCESSING'] = 'true';
            $this->components->twoColumnDetail('LLM', '<fg=green>openai / gpt-4o-mini (default)</>');
        } else {
            $this->chooseLlmDriver();
        }

        // ── Step 7: Vector store-specific setup ─────────────────────────────
        $this->newLine();
        $this->sectionHeader('Vector Store Setup', 7, 7);
        if ($vectorStore === 'qdrant' && ! $quick) {
            $this->setupQdrant();
        } elseif ($vectorStore === 'pgvector') {
            $this->components->info('pgvector: the migration already created `telescope_vectors`. No extra service needed.');
        } else {
            $this->components->info('Skipped in --quick mode. Run `telescope-sarto:status` to verify connectivity.');
        }

        // ── Write .env ───────────────────────────────────────────────────────
        $this->newLine();
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->writeEnv();

        // ── Done ─────────────────────────────────────────────────────────────
        $this->newLine();
        $this->components->info('Telescope Sarto installed successfully!');
        $this->newLine();
        $this->line('🎉  Open the UI: <fg=blue>' . url('/telescope-sarto') . '</>');
        $this->newLine();
        $this->line('<fg=yellow>Useful commands:</>');
        $this->components->bulletList([
            'php artisan telescope-sarto:sync-entries   — backfill existing entries into the vector store',
            'php artisan telescope-sarto:status         — check connection health and entry counts',
            'php artisan telescope-sarto:configure      — reconfigure providers at any time',
        ]);

        return Command::SUCCESS;
    }
}

