<?php

namespace DevSarto\TelescopeLens\Services;

use GuzzleHttp\Client;
use DevSarto\TelescopeLens\Contracts\LLMProvider;
use DevSarto\TelescopeLens\Services\LLM\AnthropicProvider;
use DevSarto\TelescopeLens\Services\LLM\GeminiProvider;
use DevSarto\TelescopeLens\Services\LLM\GroqProvider;
use DevSarto\TelescopeLens\Services\LLM\HuggingFaceProvider;
use DevSarto\TelescopeLens\Services\LLM\MistralProvider;
use DevSarto\TelescopeLens\Services\LLM\OllamaProvider;
use DevSarto\TelescopeLens\Services\LLM\OpenAIProvider;
use DevSarto\TelescopeLens\Services\LLM\OpenRouterProvider;

class LLMAdapter implements LLMProvider
{
    protected string $driver;
    protected ?string $apiKey;
    protected Client $http;

    protected const SYSTEM_PROMPT = <<<'PROMPT'
You are a search intent parser for Laravel Telescope logs.
Given a user query, return a JSON object with exactly these keys:
- "cleaned_query": a concise, semantically rich version of the query for embedding search (string)
- "filters": an object of exact-match filters — use only keys from the allowed list below (object, may be empty {})
- "exclude": array of entry type strings to exclude from results (array, may be empty [])
- "time_hint": one of "15m", "1h", "6h", "24h", "7d", "30d" or null

Allowed filter keys and their expected types:
  type            string   — one of: request, query, exception, job, log, cache, command, gate, model, notification, event, mail, schedule, redis, client_request
  status          string   — HTTP response status code e.g. "500", "404"
  method          string   — HTTP method: GET, POST, PUT, PATCH, DELETE
  level           string   — log level: debug, info, notice, warning, error, critical, alert, emergency
  user_id         integer  — authenticated user ID
  user_email      string   — authenticated user email address
  tag             string   — a Telescope tag
  slow            boolean  — true to return only slow queries / slow requests
  uri_contains    string   — partial URI to match, e.g. "/api/orders"
  sql_contains    string   — partial SQL to match, e.g. "SELECT * FROM orders"
  exception_class string   — exception class name, e.g. "QueryException"
  queue           string   — queue name for job entries
  connection      string   — database or queue connection name

Do NOT invent filter keys. Respond ONLY with the JSON object, no explanation, no markdown.
PROMPT;

    public function __construct(string $driver = null, ?string $apiKey = null, ?Client $http = null)
    {
        $this->driver = $driver ?? config('telescope-lens.llm.driver', 'openai');
        $this->apiKey = $apiKey;
        $this->http   = $http ?? new Client(['timeout' => 15.0]);
    }

    /**
     * Parse a raw user query into structured search intent.
     *
     * @return array{cleaned_query: string, filters: array, exclude: array, time_hint: string|null}
     * @throws \RuntimeException
     */
    public function parseIntent(string $query): array
    {
        $raw = $this->dispatch($this->driver, self::SYSTEM_PROMPT, $query, 256);
        return $this->parseJsonResponse($raw);
    }

    /**
     * Free-form chat completion (used for AI Explain). Returns plain text.
     * Throws \RuntimeException on transport failure — caller must handle.
     */
    public function chat(string $system, string $user, int $maxTokens = 800): string
    {
        return trim($this->dispatch($this->driver, $system, $user, $maxTokens));
    }

    private function dispatch(string $driver, string $system, string $user, int $maxTokens): string
    {
        return $this->resolveProvider($driver)->chat($system, $user, $maxTokens);
    }

    private function resolveProvider(string $driver): LLMProvider
    {
        return match ($driver) {
            'openai'      => new OpenAIProvider($this->apiKey, $this->http),
            'anthropic'   => new AnthropicProvider($this->apiKey, $this->http),
            'openrouter'  => new OpenRouterProvider($this->apiKey, $this->http),
            'ollama'      => new OllamaProvider($this->apiKey, $this->http),
            'huggingface' => new HuggingFaceProvider($this->apiKey, $this->http),
            'groq'        => new GroqProvider($this->apiKey, $this->http),
            'gemini'      => new GeminiProvider($this->apiKey, $this->http),
            'mistral'     => new MistralProvider($this->apiKey, $this->http),
            default       => throw new \RuntimeException("Unknown LLM driver: {$driver}"),
        };
    }

    // ─── JSON extraction ─────────────────────────────────────────────────────

    /**
     * Allow-list of filter keys the LLM is permitted to emit. Anything else is
     * silently dropped — the LLM is untrusted input and must not be able to
     * inject scope-changing keys (user_id, before_sequence, batch_id, etc.).
     */
    private const ALLOWED_FILTER_KEYS = [
        'type', 'status', 'method', 'level', 'user_email', 'tag', 'slow',
        'uri_contains', 'sql_contains', 'exception_class', 'queue', 'connection',
    ];

    private const ALLOWED_TIME_HINTS = ['15m', '1h', '6h', '24h', '7d', '30d'];

    /**
     * @throws \RuntimeException
     */
    private function parseJsonResponse(string $raw): array
    {
        // Strip markdown code blocks if present
        $clean = preg_replace('/^```(?:json)?\s*/m', '', $raw) ?? $raw;
        $clean = preg_replace('/\s*```$/m', '', $clean) ?? $clean;

        $json = $this->extractFirstJsonObject($clean);
        if ($json === null) {
            throw new \RuntimeException('LLM returned non-JSON response: ' . substr($raw, 0, 200));
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('LLM returned invalid JSON: ' . substr($raw, 0, 200));
        }

        return [
            'cleaned_query' => is_string($decoded['cleaned_query'] ?? null) ? $decoded['cleaned_query'] : '',
            'filters'       => $this->whitelistFilters($decoded['filters'] ?? null),
            'exclude'       => $this->sanitizeExclude($decoded['exclude'] ?? null),
            'time_hint'     => $this->validateTimeHint($decoded['time_hint'] ?? null),
        ];
    }

    /**
     * Stack-based extraction of the first balanced JSON object in a string.
     * Avoids the greedy `\{.*\}` regex pitfall when an LLM emits trailing text
     * or multiple JSON blocks. Respects strings and escapes.
     */
    private function extractFirstJsonObject(string $s): ?string
    {
        $len = strlen($s);
        $start = -1;
        $depth = 0;
        $inString = false;
        $escape = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];

            if ($inString) {
                if ($escape) {
                    $escape = false;
                } elseif ($ch === '\\') {
                    $escape = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($ch === '"') {
                $inString = true;
                continue;
            }

            if ($ch === '{') {
                if ($depth === 0) {
                    $start = $i;
                }
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0 && $start !== -1) {
                    return substr($s, $start, $i - $start + 1);
                }
            }
        }

        return null;
    }

    private function whitelistFilters(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (self::ALLOWED_FILTER_KEYS as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $value = $raw[$key];
            if (is_array($value) || is_object($value) || $value === null || $value === '') {
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }

    private function sanitizeExclude(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        return array_values(array_filter(
            $raw,
            fn ($v) => is_string($v) && $v !== '',
        ));
    }

    private function validateTimeHint(mixed $raw): ?string
    {
        return is_string($raw) && in_array($raw, self::ALLOWED_TIME_HINTS, true) ? $raw : null;
    }
}
