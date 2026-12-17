<?php

namespace DevSarto\TelescopeLens\Commands\Concerns;

use DevSarto\TelescopeLens\Support\LensLog;
use GuzzleHttp\Client;

use DevSarto\TelescopeLens\Support\PublishedConfig;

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
                'none'        => 'None           — keyword search only (set up later)',
                'openai'      => 'OpenAI         — text-embedding-3-small   (1536-dim, paid)',
                'ollama'      => 'Ollama         — nomic-embed-text          (768-dim,  local, no key)',
                'mistral'     => 'Mistral AI     — mistral-embed             (1024-dim, affordable)',
                'jina'        => 'Jina AI        — jina-embeddings-v3        (1024-dim, free 1M tokens/mo)',
                'voyageai'    => 'Voyage AI      — voyage-3-lite             (512-dim,  free 50M tokens/mo)',
                'cohere'      => 'Cohere         — embed-english-v3.0        (1024-dim, free trial)',
                'huggingface' => 'HuggingFace    — BAAI/bge-m3               (1024-dim, free API)',
                'custom'      => 'Custom URL     — any /v1/embeddings endpoint',
            ],
            default: 'none',
            hint: 'Voyage AI & Jina AI have generous free tiers. Ollama is fully local.',
        );

        $this->envWrites['TELESCOPE_LENS_EMBEDDING_PROVIDER'] = $provider;
        $this->chosenEmbeddingProvider = $provider;

        if ($provider === 'none') {
            $this->components->twoColumnDetail('Embedding provider', '<fg=gray>none — keyword search</>');

            return;
        }

        switch ($provider) {
            case 'openai':
                $model = text('OpenAI embedding model', default: 'text-embedding-3-small',
                    hint: 'text-embedding-3-small (1536-dim) · text-embedding-3-large (3072-dim) · text-embedding-ada-002 (1536-dim)');
                $key   = password('OpenAI API key', hint: 'Leave blank to read OPENAI_API_KEY from .env') ?: null;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = 1536;
                if ($key) {
                    $this->envWrites['OPENAI_API_KEY'] = $key;
                    $this->chosenEmbeddingApiKey        = $key;
                }
                break;

            case 'ollama':
                $url   = text('Ollama base URL', default: 'http://localhost:11434');
                $model = text('Ollama embedding model', default: 'nomic-embed-text',
                    hint: 'nomic-embed-text (768-dim) · mxbai-embed-large (1024-dim) · bge-m3 (1024-dim)');
                $dim   = (int) text('Vector dimension for chosen model', default: '768');
                $this->envWrites['OLLAMA_URL']            = $url;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['OLLAMA_EMBED_MODEL']    = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM'] = $dim;
                $this->chosenOllamaUrl                    = $url;
                break;

            case 'mistral':
                $model = text('Mistral embedding model', default: 'mistral-embed',
                    hint: 'mistral-embed (1024-dim)');
                $key   = password('Mistral API key', hint: 'Leave blank to read MISTRAL_API_KEY from .env') ?: null;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = 1024;
                if ($key) {
                    $this->envWrites['MISTRAL_API_KEY'] = $key;
                    $this->chosenEmbeddingApiKey         = $key;
                }
                break;

            case 'jina':
                $model = text('Jina embedding model', default: 'jina-embeddings-v3',
                    hint: 'jina-embeddings-v3 (1024-dim) · jina-clip-v2 (1024-dim)');
                $key   = password('Jina API key', hint: 'Get free key at jina.ai — read JINA_API_KEY from .env if blank') ?: null;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = 1024;
                if ($key) {
                    $this->envWrites['JINA_API_KEY'] = $key;
                    $this->chosenEmbeddingApiKey      = $key;
                }
                break;

            case 'voyageai':
                $model = text('Voyage AI model', default: 'voyage-3-lite',
                    hint: 'voyage-3-lite (512-dim, free) · voyage-3 (1024-dim) · voyage-3-large (1024-dim)');
                $dim   = str_contains($model, 'lite') ? 512 : 1024;
                $key   = password('Voyage AI API key', hint: 'Get free key at voyageai.com — read VOYAGE_API_KEY from .env if blank') ?: null;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = $dim;
                if ($key) {
                    $this->envWrites['VOYAGE_API_KEY'] = $key;
                    $this->chosenEmbeddingApiKey        = $key;
                }
                break;

            case 'cohere':
                $model = text('Cohere embedding model', default: 'embed-english-v3.0',
                    hint: 'embed-english-v3.0 (1024-dim) · embed-multilingual-v3.0 (1024-dim)');
                $key   = password('Cohere API key', hint: 'Free trial at cohere.com — read COHERE_API_KEY from .env if blank') ?: null;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = 1024;
                if ($key) {
                    $this->envWrites['COHERE_API_KEY'] = $key;
                    $this->chosenEmbeddingApiKey        = $key;
                }
                break;

            case 'huggingface':
                $model = text('HuggingFace embedding model', default: 'BAAI/bge-m3',
                    hint: 'BAAI/bge-m3 (1024-dim, multilingual) · BAAI/bge-small-en-v1.5 (384-dim)');
                $dim   = str_contains($model, 'small') ? 384 : 1024;
                $key   = password('HuggingFace API key (HF_TOKEN)', hint: 'Leave blank to read HF_TOKEN from .env') ?: null;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = $dim;
                if ($key) {
                    $this->envWrites['HF_TOKEN']      = $key;
                    $this->chosenEmbeddingApiKey       = $key;
                }
                break;

            case 'custom':
                $url   = text('Embedding endpoint base URL', required: true,
                    hint: 'Must expose POST /v1/embeddings (OpenAI-compatible format)');
                $model = text('Model name to send in requests', default: 'custom');
                $dim   = (int) text('Vector dimension', default: '1024');
                $this->envWrites['TELESCOPE_LENS_EMBED_URL']   = $url;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = $dim;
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
            label: 'LLM for query understanding and root cause?',
            options: [
                'none'        => 'None           — no natural-language search or AI root cause (set up later)',
                'openai'      => 'OpenAI         — gpt-4o-mini              (cheap, great JSON)',
                'anthropic'   => 'Anthropic      — claude-3-5-haiku         (fast, reliable)',
                'groq'        => 'Groq           — llama-3.1-8b-instant     (ultra-fast, free tier)',
                'gemini'      => 'Google Gemini  — gemini-2.0-flash         (fast, generous free tier)',
                'mistral'     => 'Mistral AI     — mistral-small-latest     (affordable, JSON mode)',
                'ollama'      => 'Ollama         — fully local, no API key',
                'openrouter'  => 'OpenRouter     — route to any model',
                'huggingface' => 'HuggingFace    — Mistral-7B-Instruct',
            ],
            default: 'none',
            hint: 'Pick "none" to skip natural-language parsing entirely.',
        );

        if ($driver === 'none') {
            $this->envWrites['TELESCOPE_LENS_LLM_DRIVER']       = 'none';
            $this->envWrites['TELESCOPE_LENS_QUERY_PROCESSING'] = 'false';
            $this->components->twoColumnDetail('LLM', '<fg=yellow>disabled — classic search only</>');
            return;
        }

        $this->envWrites['TELESCOPE_LENS_LLM_DRIVER']       = $driver;
        $this->envWrites['TELESCOPE_LENS_QUERY_PROCESSING'] = 'true';

        switch ($driver) {
            case 'openai':
                $model = text('OpenAI LLM model', default: 'gpt-4o-mini',
                    hint: 'gpt-4o-mini · gpt-4o · gpt-4.1-mini · gpt-4.1-nano');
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

            case 'anthropic':
                $model = text('Anthropic model', default: 'claude-3-5-haiku-20241022',
                    hint: 'claude-3-5-haiku-20241022 · claude-3-5-sonnet-20241022 · claude-3-haiku-20240307');
                $key   = password('Anthropic API key', hint: 'Leave blank to read ANTHROPIC_API_KEY from .env') ?: null;
                $this->envWrites['ANTHROPIC_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['ANTHROPIC_API_KEY'] = $key;
                }
                break;

            case 'groq':
                $model = text('Groq model', default: 'llama-3.1-8b-instant',
                    hint: 'llama-3.1-8b-instant · llama-3.3-70b-versatile · gemma2-9b-it');
                $key   = password('Groq API key', hint: 'Leave blank to read GROQ_API_KEY from .env') ?: null;
                $this->envWrites['GROQ_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['GROQ_API_KEY'] = $key;
                }
                break;

            case 'gemini':
                $model = text('Gemini model', default: 'gemini-2.0-flash',
                    hint: 'gemini-2.0-flash · gemini-1.5-flash · gemini-2.0-flash-lite');
                $key   = password('Gemini API key', hint: 'Leave blank to read GEMINI_API_KEY from .env') ?: null;
                $this->envWrites['GEMINI_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['GEMINI_API_KEY'] = $key;
                }
                break;

            case 'mistral':
                $model = text('Mistral model', default: 'mistral-small-latest',
                    hint: 'mistral-small-latest · mistral-medium-latest · ministral-8b-latest');
                $key   = password('Mistral API key', hint: 'Leave blank to read MISTRAL_API_KEY from .env') ?: null;
                $this->envWrites['MISTRAL_LLM_MODEL'] = $model;
                if ($this->chosenEmbeddingProvider === 'mistral' && $this->chosenEmbeddingApiKey) {
                    $this->components->info('Reusing Mistral API key from embedding step.');
                } elseif ($key) {
                    $this->envWrites['MISTRAL_API_KEY'] = $key;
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
                $model = text('Ollama LLM model', default: 'llama3.2',
                    hint: 'llama3.2 · llama3.1 · mistral · gemma3 · qwen2.5');
                $this->envWrites['OLLAMA_LLM_MODEL'] = $model;
                break;

            case 'openrouter':
                $this->line('  <fg=gray>Popular models on OpenRouter (query parsing — choose fast & cheap):</>');
                $modelChoice = select(
                    label: 'OpenRouter model',
                    options: [
                        'meta-llama/llama-3.1-8b-instruct:free' => 'Llama 3.1 8B         — free tier',
                        'anthropic/claude-3-haiku'               => 'Claude 3 Haiku       — fast, cheap',
                        'anthropic/claude-3.5-haiku'             => 'Claude 3.5 Haiku     — smarter Haiku',
                        'openai/gpt-4o-mini'                     => 'GPT-4o mini',
                        'google/gemini-flash-1.5'                => 'Gemini Flash 1.5',
                        'mistralai/mistral-small'                => 'Mistral Small',
                        'qwen/qwen-2.5-72b-instruct'             => 'Qwen 2.5 72B',
                        'other'                                  => 'Other (enter model ID)',
                    ],
                    default: 'meta-llama/llama-3.1-8b-instruct:free',
                );
                $model = $modelChoice === 'other'
                    ? text('OpenRouter model ID', hint: 'e.g. mistralai/mixtral-8x7b-instruct')
                    : $modelChoice;
                $key = password('OpenRouter API key', hint: 'Leave blank to read OPENROUTER_API_KEY from .env') ?: null;
                $this->envWrites['OPENROUTER_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['OPENROUTER_API_KEY'] = $key;
                }
                break;

            case 'huggingface':
                $model = text('HuggingFace LLM model', default: 'mistralai/Mistral-7B-Instruct-v0.3',
                    hint: 'mistralai/Mistral-7B-Instruct-v0.3 · HuggingFaceH4/zephyr-7b-beta');
                $this->envWrites['HF_LLM_MODEL'] = $model;
                if ($this->chosenEmbeddingProvider === 'huggingface' && $this->chosenEmbeddingApiKey) {
                    $this->components->info('Reusing HuggingFace API key from embedding step.');
                } else {
                    $key = password('HuggingFace API key (HF_TOKEN)', hint: 'Leave blank to read HF_TOKEN from .env') ?: null;
                    if ($key) {
                        $this->envWrites['HF_TOKEN'] = $key;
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
        $url    = text('Qdrant URL', default: config('telescope-lens.qdrant.url', 'http://localhost:6333'));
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
            $this->line('  Then re-run: <fg=cyan>php artisan telescope-lens:install</>');
            return;
        }

        $this->components->twoColumnDetail('Qdrant', "<fg=green>✓ reachable at {$url}</>");

        $collection = text(
            'Qdrant collection name',
            default: config('telescope-lens.qdrant.collection', 'telescope_entries'),
        );
        $this->envWrites['QDRANT_COLLECTION'] = $collection;

        if (confirm("Create collection \"{$collection}\" in Qdrant?", default: true)) {
            try {
                spin(
                    fn () => app(\DevSarto\TelescopeLens\Services\QdrantService::class)->createCollection(),
                    "Ensuring Qdrant collection \"{$collection}\""
                );
                $this->components->twoColumnDetail('Collection', '<fg=green>ready</>');
            } catch (\Throwable $e) {
                LensLog::warning('Qdrant createCollection failed', ['error' => $e->getMessage()]);
                $this->components->warn('Could not create Qdrant collection. See log for details.');
            }
        }

        if (confirm('Backfill existing Telescope entries into Qdrant now?', default: false)) {
            $this->call('telescope-lens:sync-entries');
        } else {
            $this->line('  Run <fg=cyan>php artisan telescope-lens:sync-entries</> later to backfill.');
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
            // A config published before 1.2 reads only the older names: write what it reads.
            $key     = PublishedConfig::envName($key);
            $value   = str_contains((string) $value, ' ') ? "\"{$value}\"" : $value;
            $pattern = "/^{$key}=(.*)$/m";
            $legacy  = str_starts_with($key, 'TELESCOPE_LENS_') ? 'TELESCOPE_AI_' . substr($key, 15) : null;

            // An older TELESCOPE_AI_* line is renamed in place, so one setting has one line.
            if ($legacy !== null && ! preg_match($pattern, $content) && preg_match("/^{$legacy}=/m", $content)) {
                $content = preg_replace("/^{$legacy}=/m", "{$key}=", $content);
            }

            if (preg_match($pattern, $content, $m)) {
                $verb    = trim((string) $m[1]) === (string) $value ? '=' : '~';
                $content = preg_replace($pattern, "{$key}={$value}", $content);
            } else {
                $verb     = '+';
                $content .= PHP_EOL . "{$key}={$value}";
            }

            $diff[] = [$verb, $key, preg_match('/KEY|TOKEN|SECRET|PASSWORD|URL/i', $key) ? '[hidden]' : (string) $value];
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
            $connectionName = config('telescope-lens.pgvector.connection')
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
            LensLog::error('ensureVectorCheckpointTable failed', ['error' => $e->getMessage()]);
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
