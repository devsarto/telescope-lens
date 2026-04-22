<?php

namespace DevSarto\TelescopeSarto\Commands\Concerns;

use GuzzleHttp\Client;

/**
 * Shared interactive wizard steps for InstallCommand and ConfigureCommand.
 *
 * Tracks the chosen embedding provider/key so the LLM step can skip
 * re-asking for credentials when both roles share the same provider.
 */
trait HasAiProviderWizard
{
    protected array $envWrites = [];

    /** Provider chosen in the embedding step (used to skip duplicate API key prompts in LLM step). */
    protected ?string $chosenEmbeddingProvider = null;
    protected ?string $chosenEmbeddingApiKey   = null;
    protected ?string $chosenOllamaUrl         = null;

    // ──────────────────────────────────────────────────────────────────────────
    // Vector store
    // ──────────────────────────────────────────────────────────────────────────

    protected function chooseVectorStore(): string
    {
        $options = [
            'qdrant'   => 'Qdrant    — dedicated vector DB, best performance',
            'pgvector' => 'pgvector  — PostgreSQL extension, no extra service',
        ];

        $choice = $this->choice('Which vector store?', $options, 'qdrant');
        $driver = str_starts_with($choice, 'qdrant') ? 'qdrant' : 'pgvector';

        $this->envWrites['TELESCOPE_VECTOR_STORE'] = $driver;
        $this->components->twoColumnDetail('Vector store', "<fg=green>{$driver}</>");

        return $driver;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Embedding provider
    // ──────────────────────────────────────────────────────────────────────────

    protected function chooseEmbeddingProvider(): void
    {
        $this->line('  <fg=gray>Converts entry text to float vectors for semantic search.</>');
        $this->line('  <fg=gray>Uses a sentence-transformer model — separate from the LLM.</>');
        $this->newLine();

        $providers = [
            'huggingface' => 'HuggingFace  — free API, BAAI/bge-small-en-v1.5 (recommended)',
            'openai'      => 'OpenAI       — text-embedding-3-small (requires API key)',
            'ollama'      => 'Ollama       — local, nomic-embed-text (no API key needed)',
            'custom'      => 'Custom URL   — any OpenAI-compatible embedding endpoint',
        ];

        $choice   = $this->choice('Embedding provider?', $providers, 'huggingface');
        $provider = $this->normaliseChoice($choice, array_keys($providers));

        $this->envWrites['TELESCOPE_AI_EMBEDDING_PROVIDER'] = $provider;
        $this->chosenEmbeddingProvider = $provider;

        switch ($provider) {
            case 'huggingface':
                $model = $this->ask('HuggingFace embedding model', 'BAAI/bge-small-en-v1.5');
                $key   = $this->secret('HuggingFace API key (blank = use HF_API_KEY from .env)') ?: null;
                $this->envWrites['TELESCOPE_AI_EMBED_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['HF_API_KEY']       = $key;
                    $this->chosenEmbeddingApiKey          = $key;
                }
                break;

            case 'openai':
                $model = $this->ask('OpenAI embedding model', 'text-embedding-3-small');
                $key   = $this->secret('OpenAI API key (blank = use OPENAI_API_KEY from .env)') ?: null;
                $this->envWrites['TELESCOPE_AI_EMBED_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['OPENAI_API_KEY'] = $key;
                    $this->chosenEmbeddingApiKey        = $key;
                }
                break;

            case 'ollama':
                $url   = $this->ask('Ollama base URL', 'http://localhost:11434');
                $model = $this->ask('Ollama embedding model', 'nomic-embed-text');
                $this->envWrites['OLLAMA_URL']            = $url;
                $this->envWrites['TELESCOPE_AI_EMBED_MODEL'] = $model;
                $this->envWrites['OLLAMA_EMBED_MODEL']    = $model;
                $this->chosenOllamaUrl                    = $url;
                break;

            case 'custom':
                $url   = $this->ask('Custom embedding endpoint URL');
                $model = $this->ask('Model name to send in requests', 'custom');
                $this->envWrites['TELESCOPE_AI_EMBED_URL']   = $url;
                $this->envWrites['TELESCOPE_AI_EMBED_MODEL'] = $model;
                break;
        }

        $this->components->twoColumnDetail('Embedding provider', "<fg=green>{$provider}</>");
    }

    // ──────────────────────────────────────────────────────────────────────────
    // LLM driver
    // ──────────────────────────────────────────────────────────────────────────

    protected function chooseLlmDriver(): void
    {
        $this->line('  <fg=gray>Parses natural language queries into structured filters.</>');
        $this->line('  <fg=gray>Classic keyword search never calls the LLM.</>');
        $this->newLine();

        $drivers = [
            'openai'      => 'OpenAI         — gpt-4o-mini (recommended, requires API key)',
            'groq'        => 'Groq           — llama3-8b-8192, ultra-fast free tier',
            'gemini'      => 'Google Gemini  — gemini-1.5-flash',
            'anthropic'   => 'Anthropic      — claude-3-haiku',
            'ollama'      => 'Ollama         — fully local, no API key needed',
            'openrouter'  => 'OpenRouter     — route to any model',
            'huggingface' => 'HuggingFace    — Mistral-7B-Instruct',
            'none'        => 'None           — disable LLM, use classic keyword search only',
        ];

        $choice = $this->choice('LLM for query understanding?', $drivers, 'openai');
        $driver = $this->normaliseChoice($choice, array_keys($drivers));

        if ($driver === 'none') {
            $this->envWrites['TELESCOPE_AI_QUERY_PROCESSING'] = 'false';
            $this->components->twoColumnDetail('LLM', '<fg=yellow>disabled — classic search only</>');
            return;
        }

        $this->envWrites['TELESCOPE_AI_LLM_DRIVER']       = $driver;
        $this->envWrites['TELESCOPE_AI_QUERY_PROCESSING'] = 'true';

        switch ($driver) {
            case 'openai':
                $model = $this->ask('OpenAI LLM model', 'gpt-4o-mini');
                $this->envWrites['OPENAI_LLM_MODEL'] = $model;
                if ($this->chosenEmbeddingProvider === 'openai' && $this->chosenEmbeddingApiKey) {
                    $this->line('  <fg=green>✓ Reusing OpenAI API key from embedding step.</>');
                } else {
                    $key = $this->secret('OpenAI API key (blank = use OPENAI_API_KEY from .env)') ?: null;
                    if ($key) {
                        $this->envWrites['OPENAI_API_KEY'] = $key;
                    }
                }
                break;

            case 'groq':
                $model = $this->ask('Groq model', 'llama3-8b-8192');
                $key   = $this->secret('Groq API key (blank = use GROQ_API_KEY from .env)') ?: null;
                $this->envWrites['GROQ_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['GROQ_API_KEY'] = $key;
                }
                break;

            case 'gemini':
                $model = $this->ask('Gemini model', 'gemini-1.5-flash');
                $key   = $this->secret('Gemini API key (blank = use GEMINI_API_KEY from .env)') ?: null;
                $this->envWrites['GEMINI_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['GEMINI_API_KEY'] = $key;
                }
                break;

            case 'anthropic':
                $model = $this->ask('Anthropic model', 'claude-3-haiku-20240307');
                $key   = $this->secret('Anthropic API key (blank = use ANTHROPIC_API_KEY from .env)') ?: null;
                $this->envWrites['ANTHROPIC_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['ANTHROPIC_API_KEY'] = $key;
                }
                break;

            case 'ollama':
                if ($this->chosenEmbeddingProvider === 'ollama' && $this->chosenOllamaUrl) {
                    $this->line("  <fg=green>✓ Reusing Ollama URL from embedding step: {$this->chosenOllamaUrl}</>");
                    $this->envWrites['OLLAMA_URL'] = $this->chosenOllamaUrl;
                } else {
                    $url = $this->ask('Ollama base URL', 'http://localhost:11434');
                    $this->envWrites['OLLAMA_URL'] = $url;
                }
                $model = $this->ask('Ollama LLM model', 'llama3');
                $this->envWrites['OLLAMA_LLM_MODEL'] = $model;
                break;

            case 'openrouter':
                $model = $this->ask('OpenRouter model', 'mistralai/mistral-7b-instruct');
                $key   = $this->secret('OpenRouter API key (blank = use OPENROUTER_API_KEY from .env)') ?: null;
                $this->envWrites['OPENROUTER_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['OPENROUTER_API_KEY'] = $key;
                }
                break;

            case 'huggingface':
                $model = $this->ask('HuggingFace LLM model', 'mistralai/Mistral-7B-Instruct-v0.2');
                $this->envWrites['HF_LLM_MODEL'] = $model;
                if ($this->chosenEmbeddingProvider === 'huggingface' && $this->chosenEmbeddingApiKey) {
                    $this->line('  <fg=green>✓ Reusing HuggingFace API key from embedding step.</>');
                } else {
                    $key = $this->secret('HuggingFace API key (blank = use HF_API_KEY from .env)') ?: null;
                    if ($key) {
                        $this->envWrites['HF_API_KEY'] = $key;
                    }
                }
                break;
        }

        $this->components->twoColumnDetail('LLM driver', "<fg=green>{$driver}</>");
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Qdrant-specific setup
    // ──────────────────────────────────────────────────────────────────────────

    protected function setupQdrant(): void
    {
        $url    = $this->ask('Qdrant URL', config('telescope-sarto.qdrant.url', 'http://localhost:6333'));
        $apiKey = $this->secret('Qdrant API key (blank for local Qdrant without auth)') ?: null;

        $this->envWrites['QDRANT_URL'] = $url;
        if ($apiKey) {
            $this->envWrites['QDRANT_API_KEY'] = $apiKey;
        }

        $parsed = parse_url($url);
        $host   = $parsed['host'] ?? 'localhost';
        $port   = $parsed['port'] ?? 6333;

        if (! $this->isQdrantRunning($host, $port)) {
            $this->newLine();
            $this->components->warn("Qdrant not reachable at {$url}");
            $this->line('  Start it: <fg=cyan>docker run -d --name qdrant -p 6333:6333 qdrant/qdrant</>');
            $this->line('  Or use Qdrant Cloud: <fg=blue>https://cloud.qdrant.io</>');
            $this->line('  Then re-run: <fg=cyan>php artisan telescope-sarto:install</>');
            return;
        }

        $this->components->twoColumnDetail('Qdrant', "<fg=green>✓ reachable at {$url}</>");

        $collection = $this->ask(
            'Qdrant collection name',
            config('telescope-sarto.qdrant.collection', 'telescope_entries')
        );
        $this->envWrites['QDRANT_COLLECTION'] = $collection;

        if ($this->confirm("Create collection \"{$collection}\" in Qdrant?", true)) {
            $this->components->task("Creating Qdrant collection \"{$collection}\"", function () {
                try {
                    app(\DevSarto\TelescopeSarto\Services\QdrantService::class)->createCollection();
                    return true;
                } catch (\Throwable $e) {
                    $this->line('  <fg=yellow>' . $e->getMessage() . ' (may already exist — that is fine)</>');
                    return true;
                }
            });
        }

        if ($this->confirm('Backfill existing Telescope entries into Qdrant now?', false)) {
            $this->call('telescope-sarto:sync-entries');
        } else {
            $this->line('  Run <fg=cyan>php artisan telescope-sarto:sync-entries</> later to backfill.');
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Write .env
    // ──────────────────────────────────────────────────────────────────────────

    protected function writeEnv(): void
    {
        if (empty($this->envWrites)) {
            return;
        }

        $envPath = base_path('.env');
        if (! file_exists($envPath)) {
            $this->components->warn('.env file not found — skipping env write.');
            return;
        }

        $content = file_get_contents($envPath);
        $wrote   = [];

        foreach ($this->envWrites as $key => $value) {
            $value   = str_contains((string) $value, ' ') ? "\"{$value}\"" : $value;
            $pattern = "/^{$key}=.*/m";

            if (preg_match($pattern, $content)) {
                $content = preg_replace($pattern, "{$key}={$value}", $content);
            } else {
                $content .= PHP_EOL . "{$key}={$value}";
            }

            $wrote[] = [$key, (string) $value];
        }

        file_put_contents($envPath, $content);

        $this->newLine();
        $this->components->info('Written to .env:');
        foreach ($wrote as [$key, $value]) {
            $this->components->twoColumnDetail("  {$key}", "<fg=gray>{$value}</>");
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────────────

    protected function sectionHeader(string $title, int $step, int $total): void
    {
        $this->line("<fg=cyan;options=bold>━━ Step {$step}/{$total} — {$title} ━━</>");
        $this->newLine();
    }

    protected function normaliseChoice(string $choice, array $keys): string
    {
        foreach ($keys as $key) {
            if ($choice === $key || str_starts_with($choice, $key)) {
                return $key;
            }
        }

        return $keys[0];
    }

    protected function isQdrantRunning(string $host, int $port): bool
    {
        try {
            $response = (new Client(['timeout' => 3]))->get("http://{$host}:{$port}/");
            return $response->getStatusCode() === 200;
        } catch (\Throwable) {
            return false;
        }
    }
}
