<?php

namespace DevSarto\TelescopeSarto\Commands;

use Illuminate\Console\Command;
use DevSarto\TelescopeSarto\Services\QdrantService;

class InstallCommand extends Command
{
    protected $signature = 'telescope-sarto:install {--force : Overwrite existing config/views}';
    protected $description = 'Install Telescope Sarto — publish config and initialize Qdrant.';

    /**
     * Execute the install command.
     *
     * @return int
     */
    public function handle(): int
    {
        $this->info('🧠 Installing Telescope Sarto...');

        // Publish configuration
        $this->call('vendor:publish', [
            '--tag' => 'telescope-sarto-config',
            '--force' => $this->option('force')
        ]);

        // Publish views
        if ($this->confirm('Inject Telescope Sarto AI search into Telescope default UI?', true)) {
            $this->call('vendor:publish', [
                '--tag' => 'telescope-sarto-telescope-views',
                '--force' => $this->option('force')
            ]);
        }

        // Run database migration for new fields
        if ($this->confirm('Run database migration to add new fields to telescope_entries?', true)) {
            $this->call('migrate');
        }

        // Setup Qdrant if configured
        if ($this->confirm('Setup Qdrant collection via telescope-sarto:sync-entries?', false)) {
            $this->call('telescope-sarto:sync-entries');
        }

        $this->newLine();
        $this->info('✅ Telescope Sarto installed successfully!');
        $this->newLine();
        
        $this->line('🎉 <fg=green>You can now access Telescope Sarto at:</fg=green>');
        $this->line('   <fg=blue>' . url('/telescope-sarto') . '</fg=blue>');
        $this->newLine();
        
        $this->line('<fg=yellow>Quick Start:</fg=yellow>');
        $this->line('  1. Visit the URL above');
        $this->line('  2. Try searching: "database errors in last hour"');
        $this->line('  3. Use filters for specific batch IDs or types');
        $this->newLine();
        
        if (config('telescope-sarto.qdrant.enabled', false)) {
            $this->line('<fg=green>AI Features Active:</fg=green> Semantic search enabled');
        } else {
            $this->line('<fg=yellow>AI Features:</fg=yellow> Configure Qdrant for semantic search');
        }

        return Command::SUCCESS;
    }

    /**
     * Check if Qdrant is running.
     *
     * @param string $url
     * @param int $port
     * @return bool
     */
    protected function isQdrantRunning(string $url, int $port): bool
    {
        try {
            $client = new \GuzzleHttp\Client();
            $response = $client->get("$url:$port/");
            return $response->getStatusCode() === 200;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Prepare the embedding model.
     *
     * @return bool
     */
    protected function prepareEmbeddingModel(): bool
    {
        $modelPath = config('telescope-sarto.embedding.model', 'storage/models/all-MiniLM-L6-v2');

        if (file_exists($modelPath)) {
            $this->info("Embedding model already exists at $modelPath.");
            return true;
        }

        $this->info("Downloading embedding model to $modelPath...");
        try {
            $url = 'https://huggingface.co/sentence-transformers/all-MiniLM-L6-v2/resolve/main/model.zip';
            $tempZip = storage_path('app/model.zip');

            // Download the model
            file_put_contents($tempZip, fopen($url, 'r'));

            // Extract the model
            $zip = new \ZipArchive();
            if ($zip->open($tempZip) === true) {
                $zip->extractTo(dirname($modelPath));
                $zip->close();
                unlink($tempZip);
                $this->info('Embedding model downloaded and extracted successfully.');
                return true;
            } else {
                $this->error('Failed to extract the embedding model.');
                return false;
            }
        } catch (\Throwable $e) {
            $this->error('Failed to download the embedding model: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Check if Docker is available on the system.
     *
     * @return bool
     */
    protected function isDockerAvailable(): bool
    {
        exec('docker --version', $output, $returnVar);
        return $returnVar === 0;
    }
}
