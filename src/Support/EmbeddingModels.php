<?php

namespace DevSarto\TelescopeLens\Support;

/**
 * Which embedding model is used, and how long its vectors are. The vector store is created
 * for that length and refuses any other.
 */
class EmbeddingModels
{
    /** The config default before 1.4: a model only Hugging Face and the local script have. */
    private const OLD_DEFAULT = 'all-MiniLM-L6-v2';

    private const DEFAULTS = [
        'openai'      => 'text-embedding-3-small',
        'mistral'     => 'mistral-embed',
        'jina'        => 'jina-embeddings-v3',
        'voyageai'    => 'voyage-3-lite',
        'cohere'      => 'embed-english-v3.0',
        'ollama'      => 'nomic-embed-text',
        'huggingface' => 'sentence-transformers/all-MiniLM-L6-v2',
        'hf_api'      => 'sentence-transformers/all-MiniLM-L6-v2',
        'auto'        => 'sentence-transformers/all-MiniLM-L6-v2',
    ];

    private const DIMENSIONS = [
        'text-embedding-3-small'                 => 1536,
        'text-embedding-3-large'                 => 3072,
        'text-embedding-ada-002'                 => 1536,
        'mistral-embed'                          => 1024,
        'jina-embeddings-v3'                     => 1024,
        'jina-clip-v2'                           => 1024,
        'voyage-3-lite'                          => 512,
        'voyage-3'                               => 1024,
        'voyage-3-large'                         => 1024,
        'embed-english-v3.0'                     => 1024,
        'embed-multilingual-v3.0'                => 1024,
        'nomic-embed-text'                       => 768,
        'mxbai-embed-large'                      => 1024,
        'bge-m3'                                 => 1024,
        'BAAI/bge-m3'                            => 1024,
        'BAAI/bge-small-en-v1.5'                 => 384,
        'all-MiniLM-L6-v2'                       => 384,
        'sentence-transformers/all-MiniLM-L6-v2' => 384,
    ];

    private const FALLBACK_DIMENSIONS = 384;

    /** The configured model, or the provider's own default when none was chosen. */
    public static function modelFor(string $provider): string
    {
        $configured = trim((string) config($provider === 'ollama'
            ? 'telescope-lens.embedding.ollama_model'
            : 'telescope-lens.embedding.model'));

        if ($configured === '' || ($configured === self::OLD_DEFAULT && isset(self::DEFAULTS[$provider]))) {
            return self::DEFAULTS[$provider] ?? self::OLD_DEFAULT;
        }

        return $configured;
    }

    /** The length of a model's vectors, or null when this package does not know the model. */
    public static function dimensionsOf(string $model): ?int
    {
        return self::DIMENSIONS[$model] ?? self::DIMENSIONS[explode(':', $model)[0]] ?? null;
    }

    /**
     * The length the vector store must have. A known model decides it, whatever
     * TELESCOPE_LENS_EMBED_DIM says; the setting is for models this package does not know.
     */
    public static function dimensions(): int
    {
        $provider = EmbeddingAvailability::provider();
        $known    = $provider === 'custom' ? null : static::dimensionsOf(static::modelFor($provider));

        return $known ?? ((int) config('telescope-lens.embedding.dimensions') ?: self::FALLBACK_DIMENSIONS);
    }

    /** What to do when the store was made for vectors of another length. */
    public static function mismatch(int $stored): \RuntimeException
    {
        return new \RuntimeException(sprintf(
            'The vector store holds %d-dimension vectors, but the configured embedding model gives %d. '
            . 'Recreate it and embed everything again with: php artisan telescope-lens:sync-entries --reindex',
            $stored,
            static::dimensions(),
        ));
    }
}
