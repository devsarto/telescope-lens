<?php

namespace DevSarto\TelescopeSarto\Commands\Concerns;

use GuzzleHttp\Client;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;

/**
 * Shared interactive wizard steps for InstallCommand and ConfigureCommand.
 *
 * Uses laravel/prompts (Inquirer / Angular-CLI style) for arrow-key
 * navigation, secret prompts, and inline spinners. Falls back gracefully
 * when STDIN is not a TTY (CI / piped scripts).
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
        $driver = select(
            label: 'Which vector store?',
            options: [
                'pgvector' => 'pgvector  — PostgreSQL extension, no extra service',
                'qdrant'   => 'Qdrant    — dedicated vector DB, best at scale',
            ],
            default: 'pgvector',
            hint: 'pgvector is recommended if you already use Postgres.',
        );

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

        $provider = select(
            label: 'Embedding provider?',
            options: [
                'huggingface' => 'HuggingFace  — free API, BAAI/bge-small-en-v1.5',
                'openai'      => 'OpenAI       — text-embedding-3-small',
                'ollama'      => 'Ollama       — local, nomic-embed-text (no key)',
                'custom'      => 'Custom URL   — any OpenAI-compatible endpoint',
            ],
            default: 'huggingface',
            hint: 'HuggingFace is free; Ollama is fully local.',
        );

        $this->envWrites['TELESCOPE_AI_EMBEDDING_PROVIDER'] = $provider;
        $this->chosenEmbeddingProvider = $provider;

        switch ($provider) {
            case 'huggingface':
                $model = text('HuggingFace embedding model', default: 'BAAI/bge-small-en-v1.5');
                $key   = password('HuggingFace API key', hint: 'Leave blank to read HF_API_KEY from .env') ?: null;
                $this->envWrites['TELESCOPE_AI_EMBED_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['HF_API_KEY']       = $key;
                    $this->chosenEmbeddingApiKey          = $key;
                }
                break;

            case 'openai':
                $model = text('OpenAI embedding model', default: 'text-embedding-3-small');
                $key   = password('OpenAI API key', hint: 'Leave blank to read OPENAI_API_KEY from .env') ?: null;
                $this->envWrites['TELESCOPE_AI_EMBED_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['OPENAI_API_KEY'] = $key;
                    $this->chosenEmbeddingApiKey        = $key;
                }
                break;

            case 'ollama':
                $url   = text('Ollama base URL', default: 'http://localhost:11434');
                $model = text('Ollama embedding model', default: 'nomic-embed-text');
                $this->envWrites['OLLAMA_URL']            = $url;
                $this->envWrites['TELESCOPE_AI_EMBED_MODEL'] = $model;
                $this->envWrites['OLLAMA_EMBED_MODEL']    = $model;
                $this->chosenOllamaUrl                    = $url;
                break;

            case 'custom':
                $url   = text('Custom embedding endpoint URL', required: true);
                $model = text('Model name to send in requests', default: 'custom');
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

        $driver = select(
            label: 'LLM for query understanding?',
            options: [
                'openai'      => 'OpenAI         — gpt-4o-mini',
                'groq'        => 'Groq           — llama3-8b-8192, ultra-fast free tier',
                'gemini'      => 'Google Gemini  — gemini-1.5-flash',
                'anthropic'   => 'Anthropic      — claude-3-haiku',
                'ollama'      => 'Ollama         — fully local, no API key needed',
                'openrouter'  => 'OpenRouter     — route to any model',
                'huggingface' => 'HuggingFace    — Mistral-7B-Instruct',
                'none'        => 'None           — disable LLM (classic search only)',
            ],
            default: 'openai',
            hint: 'Pick "none" to skip natural-language parsing entirely.',
        );

        if ($driver === 'none') {
            $this->envWrites['TELESCOPE_AI_QUERY_PROCESSING'] = 'false';
            $this->components->twoColumnDetail('LLM', '<fg=yellow>disabled — classic search only</>');
            return;
        }

        $this->envWrites['TELESCOPE_AI_LLM_DRIVER']       = $driver;
        $this->envWrites['TELESCOPE_AI_QUERY_PROCESSING'] = 'true';

        switch ($driver) {
            case 'openai':
                $model = text('OpenAI LLM model', default: 'gpt-4o-mini');
                $this->envWrites['OPENAI_LLM_MODEL'] = $model;
                if ($this->chosenEmbeddingProvider === 'openai' && $this->chosenEmbeddingApiKey) {
                    $this->components->info('Reusing OpenAI API key from embedding step.');
                } else {
                    $key = password('OpenAI API key', hint: 'Leave blank to read OPENAI_API_KEY from .env') ?: null;
                    if ($key) {
                        $this->envWrites['OPENAI_API_KEY'] = $key;
                    }
                }
                break;

            case 'groq':
                $model = text('Groq model', default: 'llama3-8b-8192');
                $key   = password('Groq API key', hint: 'Leave blank to read GROQ_API_KEY from .env') ?: null;
                $this->envWrites['GROQ_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['GROQ_API_KEY'] = $key;
                }
                break;

            case 'gemini':
                $model = text('Gemini model', default: 'gemini-1.5-flash');
                $key   = password('Gemini API key', hint: 'Leave blank to read GEMINI_API_KEY from .env') ?: null;
                $this->envWrites['GEMINI_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['GEMINI_API_KEY'] = $key;
                }
                break;

            case 'anthropic':
                $model = text('Anthropic model', default: 'claude-3-haiku-20240307');
                $key   = password('Anthropic API key', hint: 'Leave blank to read ANTHROPIC_API_KEY from .env') ?: null;
                $this->envWrites['ANTHROPIC_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['ANTHROPIC_API_KEY'] = $key;
                }
                break;

            case 'ollama':
                if ($this->chosenEmbeddingProvider === 'ollama' && $this->chosenOllamaUrl) {
                    $this->components->info("Reusing Ollama URL from embedding step: {$this->chosenOllamaUrl}");
                    $this->envWrites['OLLAMA_URL'] = $this->chosenOllamaUrl;
                } else {
                    $url = text('Ollama base URL', default: 'http://localhost:11434');
                    $this->envWrites['OLLAMA_URL'] = $url;
                }
                $model = text('Ollama LLM model', default: 'llama3');
                $this->envWrites['OLLAMA_LLM_MODEL'] = $model;
                break;

            case 'openrouter':
                $model = text('OpenRouter model', default: 'mistralai/mistral-7b-instruct');
                $key   = password('OpenRouter API key', hint: 'Leave blank to read OPENROUTER_API_KEY from .env') ?: null;
                $this->envWrites['OPENROUTER_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['OPENROUTER_API_KEY'] = $key;
                }
                break;

            case 'huggingface':
                $model = text('HuggingFace LLM model', default: 'mistralai/Mistral-7B-Instruct-v0.2');
                $this->envWrites['HF_LLM_MODEL'] = $model;
                if ($this->chosenEmbeddingProvider === 'huggingface' && $this->chosenEmbeddingApiKey) {
                    $this->components->info('Reusing HuggingFace API key from embedding step.');
                } else {
                    $key = password('HuggingFace API key', hint: 'Leave blank to read HF_API_KEY from .env') ?: null;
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
        $url    = text('Qdrant URL', default: config('telescope-sarto.qdrant.url', 'http://localhost:6333'));
        $apiKey = password('Qdrant API key', hint: 'Leave blank for local Qdrant without auth') ?: null;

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

        $collection = text(
            'Qdrant collection name',
            default: config('telescope-sarto.qdrant.collection', 'telescope_entries'),
        );
        $this->envWrites['QDRANT_COLLECTION'] = $collection;

        if (confirm("Create collection \"{$collection}\" in Qdrant?", default: true)) {
            try {
                spin(
                    fn () => app(\DevSarto\TelescopeSarto\Services\QdrantService::class)->createCollection(),
                    "Ensuring Qdrant collection \"{$collection}\""
                );
                $this->components->twoColumnDetail('Collection', '<fg=green>ready</>');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('telescope-sarto: Qdrant createCollection failed', ['error' => $e->getMessage()]);
                $this->components->warn('Could not create Qdrant collection. See log for details.');
            }
        }

        if (confirm('Backfill existing Telescope entries into Qdrant now?', default: false)) {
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
        $diff    = []; // [verb, key, value]

        foreach ($this->envWrites as $key => $value) {
            $value   = str_contains((string) $value, ' ') ? "\"{$value}\"" : $value;
            $pattern = "/^{$key}=(.*)$/m";

            if (preg_match($pattern, $content, $m)) {
                $verb    = trim((string) $m[1]) === (string) $value ? '=' : '~';
                $content = preg_replace($pattern, "{$key}={$value}", $content);
            } else {
                $verb     = '+';
                $content .= PHP_EOL . "{$key}={$value}";
            }

            $diff[] = [$verb, $key, (string) $value];
        }

        file_put_contents($envPath, $content);

        $this->newLine();
        $this->components->info('.env changes:');
        foreach ($diff as [$verb, $key, $value]) {
            $colour = match ($verb) {
                '+'     => 'green',
                '~'     => 'yellow',
                default => 'gray',
            };
            $this->line("  <fg={$colour}>{$verb}</> <fg=white>{$key}</>=<fg=gray>{$value}</>");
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

    /**
     * Idempotently ensures the `telescope_vectors` checkpoint table exists on
     * the Telescope DB connection. Used as a self-heal for installs where an
     * older 000002 migration was already recorded as "run" but never created
     * the table (Qdrant path before v2.x). Returns true on success.
     */
    protected function ensureVectorCheckpointTable(): bool
    {
        try {
            $connectionName = config('telescope-sarto.pgvector.connection')
                ?: config('telescope.storage.database.connection');

            $schema = \Illuminate\Support\Facades\Schema::connection($connectionName);

            if ($schema->hasTable('telescope_vectors')) {
                return true;
            }

            $schema->create('telescope_vectors', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->string('uuid', 36)->primary();
                $table->string('type', 50)->index();
                $table->text('content')->nullable();
                $table->string('content_hash', 32)->nullable();
                $table->string('batch_id', 36)->nullable();
                $table->string('family_hash', 64)->nullable();
                $table->boolean('should_display_on_index')->default(true);
                $table->json('tags')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('embedded_at')->nullable();

                $table->index('batch_id');
                $table->index('created_at');
            });

            return true;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('telescope-sarto: ensureVectorCheckpointTable failed', ['error' => $e->getMessage()]);
            return false;
        }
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
