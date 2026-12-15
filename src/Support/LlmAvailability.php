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
            return 'No LLM driver configured. Set TELESCOPE_AI_PROVIDER and the matching API key.';
        }

        return null;
    }
}
