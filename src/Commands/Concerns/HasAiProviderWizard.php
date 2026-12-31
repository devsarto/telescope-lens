<?php

namespace DevSarto\TelescopeLens\Commands\Concerns;

use DevSarto\TelescopeLens\Contracts\EmbedderContract;
use DevSarto\TelescopeLens\Contracts\PreparesVectorStore;
use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Services\Embedder;
use DevSarto\TelescopeLens\Services\VectorTable;
use DevSarto\TelescopeLens\Support\EmbeddingModels;
use DevSarto\TelescopeLens\Support\EnvFile;
use DevSarto\TelescopeLens\Support\LensLog;
use DevSarto\TelescopeLens\Support\PublishedConfig;
use Illuminate\Support\Facades\DB;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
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

    /** The config each setting fills, so that a choice counts in this process too, not from the next one on. */
    private const CONFIG_OF = [
        'TELESCOPE_VECTOR_STORE'            => ['vector_store.driver'],
        'QDRANT_URL'                        => ['qdrant.url'],
        'QDRANT_API_KEY'                    => ['qdrant.api_key'],
        'QDRANT_COLLECTION'                 => ['qdrant.collection'],
        'TELESCOPE_LENS_EMBEDDING_PROVIDER' => ['embedding.provider'],
        'TELESCOPE_LENS_EMBED_MODEL'        => ['embedding.model'],
        'TELESCOPE_LENS_EMBED_DIM'          => ['embedding.dimensions'],
        'TELESCOPE_LENS_EMBED_URL'          => ['embedding.custom_url'],
        'OLLAMA_URL'                        => ['embedding.ollama_url', 'llm.ollama.url'],
        'OLLAMA_EMBED_MODEL'                => ['embedding.ollama_model'],
        'OPENAI_API_KEY'                    => ['embedding.openai_api_key', 'llm.openai.api_key'],
        'MISTRAL_API_KEY'                   => ['embedding.mistral_api_key', 'llm.mistral.api_key'],
        'JINA_API_KEY'                      => ['embedding.jina_api_key'],
        'VOYAGE_API_KEY'                    => ['embedding.voyage_api_key'],
        'COHERE_API_KEY'                    => ['embedding.cohere_api_key'],
        'HF_TOKEN'                          => ['embedding.hf_api_key', 'llm.huggingface.api_key'],
        'TELESCOPE_LENS_LLM_DRIVER'         => ['llm.driver'],
        'ANTHROPIC_API_KEY'                 => ['llm.anthropic.api_key'],
        'GROQ_API_KEY'                      => ['llm.groq.api_key'],
        'GEMINI_API_KEY'                    => ['llm.gemini.api_key'],
        'OPENROUTER_API_KEY'                => ['llm.openrouter.api_key'],
    ];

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
            default: DB::connection(VectorTable::connectionName())->getDriverName() === 'pgsql' ? 'pgvector' : 'qdrant',
            hint: 'pgvector needs PostgreSQL: the telemetry database, or TELESCOPE_PGVECTOR_CONNECTION.',
        );

        $this->envWrites['TELESCOPE_VECTOR_STORE'] = $driver;
        $this->components->twoColumnDetail('Vector store', "<fg=green>{$driver}</>");

        if ($driver === 'qdrant') {
            $this->askForQdrant();
        }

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
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = $this->dimensionsOf($model);
                if ($key) {
                    $this->envWrites['OPENAI_API_KEY'] = $key;
                    $this->chosenEmbeddingApiKey        = $key;
                }
                break;

            case 'ollama':
                $url   = text('Ollama base URL', default: 'http://localhost:11434');
                $model = text('Ollama embedding model', default: 'nomic-embed-text',
                    hint: 'nomic-embed-text (768-dim) · mxbai-embed-large (1024-dim) · bge-m3 (1024-dim)');
                $this->envWrites['OLLAMA_URL']            = $url;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['OLLAMA_EMBED_MODEL']    = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM'] = $this->dimensionsOf($model);
                $this->chosenOllamaUrl                    = $url;
                break;

            case 'mistral':
                $model = text('Mistral embedding model', default: 'mistral-embed',
                    hint: 'mistral-embed (1024-dim)');
                $key   = password('Mistral API key', hint: 'Leave blank to read MISTRAL_API_KEY from .env') ?: null;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = $this->dimensionsOf($model);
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
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = $this->dimensionsOf($model);
                if ($key) {
                    $this->envWrites['JINA_API_KEY'] = $key;
                    $this->chosenEmbeddingApiKey      = $key;
                }
                break;

            case 'voyageai':
                $model = text('Voyage AI model', default: 'voyage-3-lite',
                    hint: 'voyage-3-lite (512-dim, free) · voyage-3 (1024-dim) · voyage-3-large (1024-dim)');
                $key   = password('Voyage AI API key', hint: 'Get free key at voyageai.com — read VOYAGE_API_KEY from .env if blank') ?: null;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = $this->dimensionsOf($model);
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
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = $this->dimensionsOf($model);
                if ($key) {
                    $this->envWrites['COHERE_API_KEY'] = $key;
                    $this->chosenEmbeddingApiKey        = $key;
                }
                break;

            case 'huggingface':
                $model = text('HuggingFace embedding model', default: 'BAAI/bge-m3',
                    hint: 'BAAI/bge-m3 (1024-dim, multilingual) · BAAI/bge-small-en-v1.5 (384-dim)');
                $key   = password('HuggingFace API key (HF_TOKEN)', hint: 'Leave blank to read HF_TOKEN from .env') ?: null;
                $this->envWrites['TELESCOPE_LENS_EMBED_MODEL'] = $model;
                $this->envWrites['TELESCOPE_LENS_EMBED_DIM']   = $this->dimensionsOf($model);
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

    /** The length of the model's vectors: known, or asked for. The vector store is created for it. */
    private function dimensionsOf(string $model): int
    {
        return EmbeddingModels::dimensionsOf($model)
            ?? (int) text("Vector dimension of {$model}", required: true, hint: 'See the model\'s documentation. The vector store takes only this length.');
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
                'openai'      => 'OpenAI         — gpt-6-luna',
                'anthropic'   => 'Anthropic      — claude-haiku-5-5',
                'groq'        => 'Groq           — openai/gpt-oss-20b',
                'gemini'      => 'Google Gemini  — gemini-3.5-flash-lite',
                'mistral'     => 'Mistral AI     — mistral-small-latest',
                'ollama'      => 'Ollama         — fully local, no API key',
                'openrouter'  => 'OpenRouter     — route to any model',
                'huggingface' => 'HuggingFace    — Llama-3.1-8B-Instruct',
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
                $model = text('OpenAI LLM model', default: 'gpt-6-luna',
                    hint: 'Any Chat Completions model. gpt-4o-mini shuts down on 14 January 2027.');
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
                $model = text('Anthropic model', default: 'claude-haiku-5-5',
                    hint: 'claude-haiku-5-5 · claude-sonnet-5-6 · claude-opus-5-6');
                $key   = password('Anthropic API key', hint: 'Leave blank to read ANTHROPIC_API_KEY from .env') ?: null;
                $this->envWrites['ANTHROPIC_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['ANTHROPIC_API_KEY'] = $key;
                }
                break;

            case 'groq':
                $model = text('Groq model', default: 'openai/gpt-oss-20b',
                    hint: 'openai/gpt-oss-20b · openai/gpt-oss-120b');
                $key   = password('Groq API key', hint: 'Leave blank to read GROQ_API_KEY from .env') ?: null;
                $this->envWrites['GROQ_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['GROQ_API_KEY'] = $key;
                }
                break;

            case 'gemini':
                $model = text('Gemini model', default: 'gemini-3.5-flash-lite',
                    hint: 'gemini-3.5-flash-lite · gemini-3.6-flash · gemini-3.8-flash');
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
                        'openrouter/free'                            => 'Free router          — picks a free model for each call',
                        'meta-llama/llama-3.1-8b-instruct'           => 'Llama 3.1 8B',
                        'anthropic/claude-haiku-5.5'                 => 'Claude Haiku 5.5',
                        'openai/gpt-6-luna'                          => 'GPT-6 Luna',
                        'mistralai/mistral-small-3.2-24b-instruct'   => 'Mistral Small 3.2',
                        'qwen/qwen-2.5-72b-instruct'                 => 'Qwen 2.5 72B',
                        'other'                                      => 'Other (enter model ID)',
                    ],
                    default: 'openrouter/free',
                );
                $model = $modelChoice === 'other'
                    ? text('OpenRouter model ID', hint: 'As listed on openrouter.ai/models')
                    : $modelChoice;
                $key = password('OpenRouter API key', hint: 'Leave blank to read OPENROUTER_API_KEY from .env') ?: null;
                $this->envWrites['OPENROUTER_LLM_MODEL'] = $model;
                if ($key) {
                    $this->envWrites['OPENROUTER_API_KEY'] = $key;
                }
                break;

            case 'huggingface':
                $model = text('HuggingFace LLM model', default: 'meta-llama/Llama-3.1-8B-Instruct',
                    hint: 'Any chat model Inference Providers serve: meta-llama/Llama-3.1-8B-Instruct · openai/gpt-oss-20b');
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

    protected function askForQdrant(): void
    {
        $url    = text('Qdrant URL', default: config('telescope-lens.qdrant.url', 'http://localhost:6333'), required: true,
            hint: 'Local: docker run -d -p 6333:6333 qdrant/qdrant · or https://… from cloud.qdrant.io. Port 6333 unless you name one.');
        $apiKey = password('Qdrant API key', hint: 'Leave blank for local Qdrant without auth') ?: null;

        $this->envWrites['QDRANT_URL'] = $url;
        if ($apiKey) {
            $this->envWrites['QDRANT_API_KEY'] = $apiKey;
        }
        $this->envWrites['QDRANT_COLLECTION'] = text(
            'Qdrant collection name',
            default: config('telescope-lens.qdrant.collection', 'telescope_entries'),
            required: true,
        );
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Finish: .env, this process's config, the vector store
    // ──────────────────────────────────────────────────────────────────────────

    /** Saves the choices, then makes the vector store ready for them. */
    protected function finishWizard(): void
    {
        $this->writeEnv();
        $this->applyToConfig();

        if ($this->laravel->configurationIsCached()) {
            $this->components->warn('Your configuration is cached: run php artisan config:cache for these settings to count.');
        }
        if ($this->embeddingsOn()) {
            $this->prepareVectorStore();
        }
    }

    private function applyToConfig(): void
    {
        foreach ($this->envWrites as $key => $value) {
            foreach (self::CONFIG_OF[$key] ?? [] as $path) {
                config(["telescope-lens.{$path}" => $value]);
            }
        }

        // Built from the old settings, if they were built at all.
        foreach ([VectorStore::class, Embedder::class, EmbedderContract::class] as $service) {
            $this->laravel->forgetInstance($service);
        }
    }

    /** Creates the pgvector column or the Qdrant collection. A store that cannot be used yet is a warning, not a failure. */
    private function prepareVectorStore(): void
    {
        $driver = (string) config('telescope-lens.vector_store.driver');

        try {
            (new VectorTable())->ensure();
            $store = $this->laravel->make(VectorStore::class);
            if ($store instanceof PreparesVectorStore) {
                $store->prepare();
            }
        } catch (\Throwable $e) {
            LensLog::warning('vector store not ready', ['store' => $driver, 'error' => $e->getMessage()]);
            $this->newLine();
            $this->components->warn("The {$driver} vector store is not ready: {$e->getMessage()}");
            $this->line('  Search uses keywords until it is. Then run <fg=cyan>php artisan telescope-lens:sync-entries</>, which sets it up.');

            return;
        }

        $this->components->twoColumnDetail('Vector store', "<fg=green>{$driver} ready, " . EmbeddingModels::dimensions() . ' dimensions</>');

        // Only after a choice was made here: a run that keeps the settings has nothing new to embed.
        if ($this->chosenEmbeddingProvider !== null && confirm('Embed the Telescope entries you already have now?', default: false)) {
            $this->call('telescope-lens:sync-entries');
        }
    }

    /** Will entries be embedded, given what is configured or about to be written? */
    protected function embeddingsOn(): bool
    {
        $provider = (string) ($this->envWrites['TELESCOPE_LENS_EMBEDDING_PROVIDER'] ?? config('telescope-lens.embedding.provider', 'none'));

        return ! in_array($provider, ['', 'none', 'off', 'disabled', 'null'], true);
    }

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
            $value   = (string) $value;
            $legacy  = str_starts_with($key, 'TELESCOPE_LENS_') ? 'TELESCOPE_AI_' . substr($key, 15) : null;

            // An older TELESCOPE_AI_* line is renamed in place, so one setting has one line.
            if ($legacy !== null && ! EnvFile::has($content, $key)) {
                $content = EnvFile::rename($content, $legacy, $key);
            }

            $verb = match (EnvFile::raw($content, $key)) {
                null                   => '+',
                EnvFile::quote($value) => '=',
                default                => '~',
            };
            $content = EnvFile::set($content, $key, $value);

            $diff[] = [$verb, $key, preg_match('/KEY|TOKEN|SECRET|PASSWORD|URL/i', $key) ? '[hidden]' : $value];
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
            (new VectorTable())->ensure();

            return true;
        } catch (\Throwable $e) {
            LensLog::error('ensureVectorCheckpointTable failed', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
