<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Vector Store Driver
    |--------------------------------------------------------------------------
    | Choose where to store entry vectors:
    |   'qdrant'   — Qdrant vector database (default, recommended for most setups)
    |   'pgvector' — PostgreSQL pgvector extension (no extra service if you already use Postgres)
    */
    'vector_store' => [
        'driver' => env('TELESCOPE_VECTOR_STORE', 'qdrant'),
    ],

    'qdrant' => [
        'enabled'    => env('TELESCOPE_AI_QDRANT_ENABLED', true),
        'url'        => env('QDRANT_URL', 'http://localhost:6333'),
        'collection' => env('QDRANT_COLLECTION', 'telescope_entries'),
        'api_key'    => env('QDRANT_API_KEY'),  // optional — required for Qdrant Cloud
    ],

    /*
    |--------------------------------------------------------------------------
    | pgvector settings (only used when vector_store.driver = 'pgvector')
    |--------------------------------------------------------------------------
    | Requires: `CREATE EXTENSION IF NOT EXISTS vector;` on your Postgres DB.
    | Run the pgvector migration: php artisan migrate
    */
    'pgvector' => [
        'connection' => env('TELESCOPE_PGVECTOR_CONNECTION', null), // null = default DB connection
    ],

    'embedding' => [
        'provider'    => env('TELESCOPE_AI_EMBEDDING_PROVIDER', env('TELESCOPE_AI_PROVIDER', 'huggingface')),
        // TELESCOPE_AI_EMBED_MODEL (preferred) or the legacy TELESCOPE_AI_EMBEDDING_MODEL both work.
        // Embedding and LLM use different model families and API endpoints — they CAN share a provider
        // (and API key) but need separate model configs.
        // Use TELESCOPE_AI_PROVIDER=openai to default both embedding and LLM to the same provider at once.
        'model'       => env('TELESCOPE_AI_EMBED_MODEL', env('TELESCOPE_AI_EMBEDDING_MODEL', 'all-MiniLM-L6-v2')),
        // Vector dimension of the chosen model. Must match the pgvector column size and Qdrant collection size.
        // Common values: 384 (bge-small, MiniLM), 512 (voyage-3-lite), 768 (nomic-embed-text),
        //                1024 (bge-m3, mistral-embed, jina-v3, cohere-v3), 1536 (text-embedding-3-small)
        'dimensions'  => (int) env('TELESCOPE_AI_EMBED_DIM', 384),
        'hf_api_key'  => env('HF_TOKEN', env('HF_API_KEY')), // HF_TOKEN is the canonical HuggingFace env var
        'ollama_url'   => env('OLLAMA_URL', 'http://localhost:11434'),
        'ollama_model' => env('OLLAMA_EMBED_MODEL', 'nomic-embed-text'),
        'custom_url'   => env('TELESCOPE_AI_EMBED_URL'),
        // Provider-specific API keys
        'openai_api_key'  => env('OPENAI_API_KEY', env('TELESCOPE_AI_API_KEY')),
        'mistral_api_key' => env('MISTRAL_API_KEY'),
        'jina_api_key'    => env('JINA_API_KEY'),
        'voyage_api_key'  => env('VOYAGE_API_KEY'),
        'cohere_api_key'  => env('COHERE_API_KEY'),
        'cache_ttl'    => 86400,
    ],

    'llm' => [
        'driver'    => env('TELESCOPE_AI_LLM_DRIVER', env('TELESCOPE_AI_PROVIDER', 'openai')),
        // drivers: 'openai' | 'anthropic' | 'openrouter' | 'ollama' | 'huggingface' | 'groq' | 'gemini' | 'mistral'

        'openai' => [
            'api_key'  => env('OPENAI_API_KEY', env('TELESCOPE_AI_API_KEY')),
            'model'    => env('OPENAI_LLM_MODEL', 'gpt-4o-mini'),
            'base_url' => 'https://api.openai.com/v1',
        ],

        'anthropic' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
            'model'   => env('ANTHROPIC_LLM_MODEL', 'claude-3-5-haiku-20241022'),
        ],

        'openrouter' => [
            'api_key' => env('OPENROUTER_API_KEY'),
            'model'   => env('OPENROUTER_LLM_MODEL', 'meta-llama/llama-3.1-8b-instruct:free'),
        ],

        'ollama' => [
            'url'   => env('OLLAMA_URL', 'http://localhost:11434'),
            'model' => env('OLLAMA_LLM_MODEL', 'llama3.2'),
        ],

        'huggingface' => [
            'api_key' => env('HF_API_KEY'),
            'model'   => env('HF_LLM_MODEL', 'mistralai/Mistral-7B-Instruct-v0.3'),
        ],

        // Groq — ultra-fast inference, OpenAI-compatible API
        'groq' => [
            'api_key' => env('GROQ_API_KEY'),
            'model'   => env('GROQ_LLM_MODEL', 'llama-3.1-8b-instant'),
        ],

        // Google Gemini
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
            'model'   => env('GEMINI_LLM_MODEL', 'gemini-2.0-flash'),
        ],

        // Mistral AI — OpenAI-compatible with JSON mode
        'mistral' => [
            'api_key' => env('MISTRAL_API_KEY'),
            'model'   => env('MISTRAL_LLM_MODEL', 'mistral-small-latest'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue settings for IndexBatchJob
    |--------------------------------------------------------------------------
    | The embedding job defaults to 'sync' so it runs immediately after each
    | Telescope entry is stored — no queue worker required. This is the right
    | default for development; Qdrant stays up-to-date with no extra setup.
    |
    | For staging / production where embedding latency matters, set:
    |   TELESCOPE_LENS_QUEUE_CONNECTION=database  (or redis, sqs, …)
    |   TELESCOPE_LENS_QUEUE=telescope            (optional dedicated queue)
    | and run:  php artisan queue:work --queue=telescope
    */
    'queue' => [
        'connection' => env('TELESCOPE_LENS_QUEUE_CONNECTION', 'sync'),
        'name'       => env('TELESCOPE_LENS_QUEUE', 'default'),
    ],

    'query_processing' => [
        'enabled'   => env('TELESCOPE_AI_QUERY_PROCESSING', true),
        'cache_ttl' => 3600,
    ],

    'batch_expansion' => [
        'enabled'        => true,
        'max_siblings'   => 50,
        'priority_types' => ['exception', 'request', 'job', 'query'],
    ],

    'route' => [
        'enabled'              => true,
        'prefix'               => env('TELESCOPE_AI_ROUTE_PREFIX', 'telescope-lens'),
        'middleware'           => ['web'],
        'production_enabled'   => env('TELESCOPE_AI_ROUTE_PRODUCTION', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    | Emails that are allowed to access the Telescope Lens dashboard.
    | When empty, access is granted to anyone who can pass the gate named
    | in 'gate'. Set 'gate' to null to disable gate checking entirely
    | (not recommended for production).
    |
    | Mirrors the pattern used by Laravel Telescope and Horizon.
    */
    'authorization' => [
        'gate'           => env('TELESCOPE_AI_GATE', 'viewTelescopeLens'),
        'allowed_emails' => [],
    ],

    'rate_limit' => [
        'search'      => 100,
        'similar'     => 60,
        'inspect'     => 120,
        'ai_explain'  => 20,
        'default'     => 120,
        'per_minutes' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP server runtime limits
    |--------------------------------------------------------------------------
    | These limits protect stdio MCP clients from oversized responses and
    | accidental heavy queries.
    */
    'mcp' => [
        'max_results'        => (int) env('TELESCOPE_AI_MCP_MAX_RESULTS', 100),
        'max_response_chars' => (int) env('TELESCOPE_AI_MCP_MAX_RESPONSE_CHARS', 50000),
        'stderr_banner'      => (bool) env('TELESCOPE_AI_MCP_STDERR_BANNER', true),
    ],

];
