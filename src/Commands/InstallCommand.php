<?php

namespace ShehabEltawel\TelescopeAI\Commands;

use Illuminate\Console\Command;
use ShehabEltawel\TelescopeAI\Services\QdrantService;

class InstallCommand extends Command
{
    protected $signature = 'telescope-ai:install {--local}';
    protected $description = 'Initialize Qdrant and (optionally) download local LLM model.';

    public function handle(): int
    {
        $this->info('Checking Qdrant connectivity...');
        $qdrant = app(QdrantService::class);
        try {
            $qdrant->createCollection();
            $this->info('Qdrant collection initialized.');
        } catch (\Throwable $e) {
            $this->error('Qdrant connection or collection creation failed: ' . $e->getMessage());
            return 1;
        }

        if ($this->option('local')) {
            $this->info('Validating llama-cpp-php...');
            if (!class_exists('LlamaPHP')) {
                $this->error('llama-cpp-php is not installed. Run: composer require llama-cpp-php/llama-cpp-php');
                return 1;
            }
            $modelPath = storage_path('models/telescope-mistral.gguf');
            if (!file_exists($modelPath)) {
                $this->info('Downloading model...');
                @mkdir(dirname($modelPath), 0777, true);
                $cmd = "wget https://huggingface.co/shehabltawel/telescope-mistral/resolve/main/model.q4_k_m.gguf -O $modelPath";
                system($cmd, $code);
                if ($code !== 0) {
                    $this->error('Model download failed.');
                    return 1;
                }
            }
            $this->info('Local model ready.');
        }
        $this->info('Install complete.');
        return 0;
    }
}
