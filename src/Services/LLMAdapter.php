<?php

namespace DevSarto\TelescopeSarto\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Cache;

class LLMAdapter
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
        $this->driver = $driver ?? config('telescope-sarto.llm.driver', 'openai');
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
        return match ($driver) {
            'openai'       => $this->callOpenAI($system, $user, $maxTokens),
            'anthropic'    => $this->callAnthropic($system, $user, $maxTokens),
            'openrouter'   => $this->callOpenRouter($system, $user, $maxTokens),
            'ollama'       => $this->callOllama($system, $user, $maxTokens),
            'huggingface'  => $this->callHuggingFace($system, $user, $maxTokens),
            'groq'         => $this->callGroq($system, $user, $maxTokens),
            'gemini'       => $this->callGemini($system, $user, $maxTokens),
            default        => throw new \RuntimeException("Unknown LLM driver: {$driver}"),
        };
    }

    // ─── Provider implementations ────────────────────────────────────────────

    private function callOpenAI(string $system, string $user, int $maxTokens): string
    {
        $key  = $this->apiKey ?? config('telescope-sarto.llm.openai.api_key');
        $model = config('telescope-sarto.llm.openai.model', 'gpt-4o-mini');

        $response = $this->http->post('https://api.openai.com/v1/chat/completions', [
            'headers' => [
                'Authorization' => "Bearer {$key}",
                'Content-Type'  => 'application/json',
            ],
            'json' => [
                'model'    => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user',   'content' => $user],
                ],
                'temperature' => 0.1,
                'max_tokens'  => $maxTokens,
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);

        return $data['choices'][0]['message']['content'] ?? '';
    }

    private function callAnthropic(string $system, string $user, int $maxTokens): string
    {
        $key   = $this->apiKey ?? config('telescope-sarto.llm.anthropic.api_key');
        $model = config('telescope-sarto.llm.anthropic.model', 'claude-3-haiku-20240307');

        $response = $this->http->post('https://api.anthropic.com/v1/messages', [
            'headers' => [
                'x-api-key'         => $key,
                'anthropic-version' => '2023-06-01',
                'Content-Type'      => 'application/json',
            ],
            'json' => [
                'model'      => $model,
                'system'     => $system,
                'messages'   => [['role' => 'user', 'content' => $user]],
                'max_tokens' => $maxTokens,
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);

        return $data['content'][0]['text'] ?? '';
    }

    private function callOpenRouter(string $system, string $user, int $maxTokens): string
    {
        $key   = $this->apiKey ?? config('telescope-sarto.llm.openrouter.api_key');
        $model = config('telescope-sarto.llm.openrouter.model', 'mistralai/mistral-7b-instruct');

        $response = $this->http->post('https://openrouter.ai/api/v1/chat/completions', [
            'headers' => [
                'Authorization' => "Bearer {$key}",
                'Content-Type'  => 'application/json',
            ],
            'json' => [
                'model'    => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user',   'content' => $user],
                ],
                'temperature' => 0.1,
                'max_tokens'  => $maxTokens,
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);

        return $data['choices'][0]['message']['content'] ?? '';
    }

    private function callOllama(string $system, string $user, int $maxTokens): string
    {
        $url   = config('telescope-sarto.llm.ollama.url', 'http://localhost:11434');
        $model = config('telescope-sarto.llm.ollama.model', 'llama3');

        $response = $this->http->post("{$url}/api/chat", [
            'headers' => ['Content-Type' => 'application/json'],
            'json'    => [
                'model'    => $model,
                'stream'   => false,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user',   'content' => $user],
                ],
                'options'  => ['num_predict' => $maxTokens],
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);

        return $data['message']['content'] ?? '';
    }

    private function callHuggingFace(string $system, string $user, int $maxTokens): string
    {
        $key   = $this->apiKey ?? config('telescope-sarto.llm.huggingface.api_key');
        $model = config('telescope-sarto.llm.huggingface.model', 'mistralai/Mistral-7B-Instruct-v0.2');

        $prompt = $system . "\n\n" . $user;

        $response = $this->http->post("https://api-inference.huggingface.co/models/{$model}", [
            'headers' => array_filter([
                'Authorization' => $key ? "Bearer {$key}" : null,
                'Content-Type'  => 'application/json',
            ]),
            'json' => [
                'inputs'     => $prompt,
                'parameters' => ['max_new_tokens' => $maxTokens, 'temperature' => 0.1],
                'options'    => ['wait_for_model' => true],
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);

        if (is_array($data) && isset($data[0]['generated_text'])) {
            return $data[0]['generated_text'];
        }

        return is_string($data) ? $data : '';
    }

    private function callGroq(string $system, string $user, int $maxTokens): string
    {
        $key   = $this->apiKey ?? config('telescope-sarto.llm.groq.api_key');
        $model = config('telescope-sarto.llm.groq.model', 'llama3-8b-8192');

        $response = $this->http->post('https://api.groq.com/openai/v1/chat/completions', [
            'headers' => [
                'Authorization' => "Bearer {$key}",
                'Content-Type'  => 'application/json',
            ],
            'json' => [
                'model'    => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user',   'content' => $user],
                ],
                'temperature' => 0.1,
                'max_tokens'  => $maxTokens,
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);
        return $data['choices'][0]['message']['content'] ?? '';
    }

    private function callGemini(string $system, string $user, int $maxTokens): string
    {
        $key   = $this->apiKey ?? config('telescope-sarto.llm.gemini.api_key');
        $model = config('telescope-sarto.llm.gemini.model', 'gemini-1.5-flash');

        $response = $this->http->post(
            "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$key}",
            [
                'headers' => ['Content-Type' => 'application/json'],
                'json'    => [
                    'contents' => [[
                        'parts' => [[
                            'text' => $system . "\n\n" . $user,
                        ]],
                    ]],
                    'generationConfig' => [
                        'temperature'     => 0.1,
                        'maxOutputTokens' => $maxTokens,
                    ],
                ],
            ]
        );

        $data = json_decode($response->getBody()->getContents(), true);
        return $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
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
