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
        'provider'   => env('TELESCOPE_AI_EMBEDDING_PROVIDER', env('TELESCOPE_AI_PROVIDER', 'huggingface')),
        // TELESCOPE_AI_EMBED_MODEL (preferred) or the legacy TELESCOPE_AI_EMBEDDING_MODEL both work.
        // Embedding and LLM use different model families and API endpoints — they CAN share a provider
        // (and API key) but need separate model configs.
        // Use TELESCOPE_AI_PROVIDER=openai to default both embedding and LLM to the same provider at once.
        'model'      => env('TELESCOPE_AI_EMBED_MODEL', env('TELESCOPE_AI_EMBEDDING_MODEL', 'all-MiniLM-L6-v2')),
        'hf_api_key' => env('HF_API_KEY'),
        'ollama_url'   => env('OLLAMA_URL', 'http://localhost:11434'),
        'ollama_model' => env('OLLAMA_EMBED_MODEL', 'nomic-embed-text'),
        'custom_url'   => env('TELESCOPE_AI_EMBED_URL'),
        'cache_ttl'    => 86400,
    ],

    'llm' => [
        'driver'    => env('TELESCOPE_AI_LLM_DRIVER', env('TELESCOPE_AI_PROVIDER', 'openai')),
        // drivers: 'openai' | 'anthropic' | 'openrouter' | 'ollama' | 'huggingface' | 'groq' | 'gemini'

        'openai' => [
            'api_key'  => env('OPENAI_API_KEY'),
            'model'    => env('OPENAI_LLM_MODEL', 'gpt-4o-mini'),
            'base_url' => 'https://api.openai.com/v1',
        ],

        'anthropic' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
            'model'   => env('ANTHROPIC_LLM_MODEL', 'claude-3-haiku-20240307'),
        ],

        'openrouter' => [
            'api_key' => env('OPENROUTER_API_KEY'),
            'model'   => env('OPENROUTER_LLM_MODEL', 'mistralai/mistral-7b-instruct'),
        ],

        'ollama' => [
            'url'   => env('OLLAMA_URL', 'http://localhost:11434'),
            'model' => env('OLLAMA_LLM_MODEL', 'llama3'),
        ],

        'huggingface' => [
            'api_key' => env('HF_API_KEY'),
            'model'   => env('HF_LLM_MODEL', 'mistralai/Mistral-7B-Instruct-v0.2'),
        ],

        // Groq — ultra-fast inference, OpenAI-compatible API
        'groq' => [
            'api_key' => env('GROQ_API_KEY'),
            'model'   => env('GROQ_LLM_MODEL', 'llama3-8b-8192'),
        ],

        // Google Gemini
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
            'model'   => env('GEMINI_LLM_MODEL', 'gemini-1.5-flash'),
        ],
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
        'prefix'               => env('TELESCOPE_AI_ROUTE_PREFIX', 'telescope-sarto'),
        'middleware'           => ['web'],
        'production_enabled'   => env('TELESCOPE_AI_ROUTE_PRODUCTION', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    | Emails that are allowed to access the Telescope Sarto dashboard.
    | When empty, access is granted to anyone who can pass the gate named
    | in 'gate'. Set 'gate' to null to disable gate checking entirely
    | (not recommended for production).
    |
    | Mirrors the pattern used by Laravel Telescope and Horizon.
    */
    'authorization' => [
        'gate'           => env('TELESCOPE_AI_GATE', 'viewTelescopeSarto'),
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
