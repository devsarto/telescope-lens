<?php

namespace DevSarto\TelescopeLens\Support;

use Illuminate\Support\Facades\Cache;

/**
 * One place that answers "should we try to embed right now?".
 *
 * Indexing runs after every Telescope batch — on the request's own process when the
 * queue connection is `sync` (the default). Two guards keep that path cheap:
 *
 *   • configured()  — false when no provider is set, or the provider needs a key that
 *                     is missing, so an unconfigured install never makes a network call.
 *   • suspended()   — a circuit breaker: after a few consecutive failures (provider
 *                     down, bad key) embedding pauses for a while instead of adding a
 *                     timeout to every request.
 */
class EmbeddingAvailability
{
    private const FAILURES_KEY  = 'telescope-lens:embedding:failures';
    private const SUSPENDED_KEY = 'telescope-lens:embedding:suspended';

    /** Providers that need an API key, and the config key that holds it. */
    private const KEYS = [
        'huggingface' => 'hf_api_key',
        'hf_api'      => 'hf_api_key',
        'openai'      => 'openai_api_key',
        'mistral'     => 'mistral_api_key',
        'jina'        => 'jina_api_key',
        'voyageai'    => 'voyage_api_key',
        'cohere'      => 'cohere_api_key',
    ];

    public static function provider(): string
    {
        return strtolower(trim((string) config('telescope-lens.embedding.provider', '')));
    }

    /** No provider chosen at all. */
    public static function isOff(): bool
    {
        return in_array(static::provider(), ['', 'none', 'off', 'disabled', 'null'], true);
    }

    /** Is an embedding provider configured with what it needs to make a call? */
    public static function configured(): bool
    {
        if (static::isOff()) {
            return false;
        }

        $provider = static::provider();

        if (isset(self::KEYS[$provider])) {
            return (string) config('telescope-lens.embedding.' . self::KEYS[$provider], '') !== '';
        }

        if ($provider === 'custom') {
            return (string) config('telescope-lens.embedding.custom_url', '') !== '';
        }

        // ollama / local / auto: reachable or not is only known by trying; the breaker covers it.
        return true;
    }

    /** Null when embedding can run; otherwise the reason to show the user. */
    public static function unavailableReason(): ?string
    {
        $provider = static::provider();

        if (static::isOff()) {
            return static::optInHint() ?? 'No embedding provider configured (TELESCOPE_LENS_EMBEDDING_PROVIDER). Search uses keywords only.';
        }

        if (! static::configured()) {
            return "The '{$provider}' embedding provider is selected but its API key or URL is missing.";
        }

        return null;
    }

    /** When no provider is chosen but the app holds a Hugging Face token for itself: how to let Telescope Lens use it. */
    public static function optInHint(): ?string
    {
        if (! static::isOff() || (string) config('telescope-lens.embedding.hf_api_key', '') === '') {
            return null;
        }

        return 'No embedding provider chosen, so search uses keywords only. The app has a Hugging Face token, but Telescope Lens uses it only when told to: set TELESCOPE_LENS_EMBEDDING_PROVIDER=huggingface.';
    }

    public static function suspended(): bool
    {
        try {
            return (bool) Cache::get(self::SUSPENDED_KEY, false);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Count a failure; returns true when this one opened the breaker. */
    public static function recordFailure(): bool
    {
        $threshold = max(1, (int) config('telescope-lens.embedding.failure_threshold', 3));
        $cooldown  = max(0, (int) config('telescope-lens.embedding.failure_cooldown', 300));

        if ($cooldown === 0) {
            return false;
        }

        try {
            Cache::add(self::FAILURES_KEY, 0, $cooldown);
            $failures = (int) Cache::increment(self::FAILURES_KEY);

            if ($failures >= $threshold) {
                Cache::put(self::SUSPENDED_KEY, true, $cooldown);
                Cache::forget(self::FAILURES_KEY);

                return true;
            }
        } catch (\Throwable) {
            // A broken cache must not turn into a broken request.
        }

        return false;
    }

    public static function recordSuccess(): void
    {
        try {
            Cache::forget(self::FAILURES_KEY);
        } catch (\Throwable) {
        }
    }

    /** Close the breaker (tests, and `telescope-lens:sync-entries`). */
    public static function resume(): void
    {
        try {
            Cache::forget(self::FAILURES_KEY);
            Cache::forget(self::SUSPENDED_KEY);
        } catch (\Throwable) {
        }
    }
}
