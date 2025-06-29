<?php

return [
    'qdrant' => [
        'url' => env('QDRANT_URL', 'http://localhost:6333'),
        'collection' => 'telescope_entries',
    ],
    'llm' => [
        'driver' => env('TELESCOPE_AI_LLM', 'huggingface'), // local|huggingface
        'local_model' => env('TELESCOPE_AI_MODEL', 'storage/models/telescope-mistral.gguf'),
        'hf_api_key' => env('HF_API_KEY'),
        'hf_model' => 'mistralai/Mistral-7B-Instruct-v0.2',
    ],
    'embedding' => [
        'model' => 'all-MiniLM-L6-v2',
        'cache_ttl' => 86400,
    ],
];
