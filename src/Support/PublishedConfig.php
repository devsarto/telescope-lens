<?php

namespace DevSarto\TelescopeLens\Support;

/**
 * The copy of config/telescope-lens.php the installer published into the application.
 *
 * Laravel merges a package's config shallowly, so a copy published before 1.2 keeps its
 * own `llm` and `embedding` sections: it reads only the TELESCOPE_AI_* names, and it can
 * turn AI on from an OPENAI_API_KEY or HF_TOKEN the app holds for itself (1.1.0 turned it
 * on by default). Commands that write settings or report on them ask here first.
 */
class PublishedConfig
{
    /** Settings renamed from TELESCOPE_AI_* to TELESCOPE_LENS_* in 1.2 (the part after the prefix). */
    public const RENAMED = [
        'API_KEY', 'EMBED_DIM', 'EMBED_FAILURE_COOLDOWN', 'EMBED_FAILURE_THRESHOLD', 'EMBED_MODEL',
        'EMBED_URL', 'EMBEDDING_PROVIDER', 'GATE', 'LLM_DRIVER', 'MCP_MAX_RESPONSE_CHARS',
        'MCP_MAX_RESULTS', 'MCP_STDERR_BANNER', 'PROVIDER', 'QDRANT_ENABLED', 'QUERY_PROCESSING',
        'ROUTE_PREFIX', 'ROUTE_PRODUCTION',
    ];

    public const UPDATE_HINT = 'php artisan vendor:publish --tag=telescope-lens-config --force, then re-apply your own changes';

    /** A published copy from before 1.2. */
    public static function isOutdated(): bool
    {
        $path = config_path('telescope-lens.php');
        if (! is_file($path)) {
            return false;
        }

        return ! str_contains((string) file_get_contents($path), 'TELESCOPE_LENS_LLM_DRIVER');
    }

    /** The .env name the application's config reads for a setting. */
    public static function envName(string $name): string
    {
        $suffix = str_starts_with($name, 'TELESCOPE_LENS_') ? substr($name, strlen('TELESCOPE_LENS_')) : null;

        return $suffix !== null && in_array($suffix, self::RENAMED, true) && static::isOutdated()
            ? 'TELESCOPE_AI_' . $suffix
            : $name;
    }
}
