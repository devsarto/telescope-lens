<?php

namespace DevSarto\TelescopeLens\Support;

/**
 * One place that answers "may we, and can we, send telemetry to an LLM?".
 */
class LlmAvailability
{
    /** Is an LLM driver configured with what it needs to make a call? */
    public static function configured(): bool
    {
        $driver = (string) config('telescope-lens.llm.driver', '');

        if ($driver === '' || $driver === 'none') {
            return false;
        }

        return $driver === 'ollama' || (string) config("telescope-lens.llm.{$driver}.api_key", '') !== '';
    }

    /** Has the application allowed telemetry digests to be sent for narrative analysis? */
    public static function analysisAllowed(): bool
    {
        return (bool) config('telescope-lens.privacy.llm_analysis', true);
    }

    /** Null when analysis can run; otherwise the reason to show the user. */
    public static function unavailableReason(): ?string
    {
        if (! static::analysisAllowed()) {
            return 'AI analysis is disabled by configuration (telescope-lens.privacy.llm_analysis).';
        }

        if (! static::configured()) {
            return static::optInHint() ?? 'No LLM driver configured. Set TELESCOPE_LENS_PROVIDER and the matching API key.';
        }

        return null;
    }

    /** When no driver is chosen but the app holds an OpenAI key for itself: how to let Telescope Lens use it. */
    public static function optInHint(): ?string
    {
        if (! in_array((string) config('telescope-lens.llm.driver', ''), ['', 'none'], true)
            || (string) config('telescope-lens.llm.openai.api_key', '') === '') {
            return null;
        }

        return 'No LLM driver chosen. The app has an OpenAI key, but Telescope Lens uses it only when told to: set TELESCOPE_LENS_LLM_DRIVER=openai.';
    }
}
