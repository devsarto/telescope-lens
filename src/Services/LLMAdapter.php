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
Given a user query, extract a JSON object with:
- "cleaned_query": a shorter, cleaner version of the query for semantic embedding (string)
- "filters": an object of exact-match filters from: type, level, status, method, queue, connection, ability, command (object, may be empty)
- "exclude": types or fields to exclude (object, may be empty)
- "time_hint": one of "1h", "24h", "7d", "30d" or null

Valid entry types: request, query, exception, job, log, cache, command, gate, model, notification, event, mail, schedule, redis, client_request

Respond ONLY with the JSON object, no explanation.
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
        $raw = match ($this->driver) {
            'openai'       => $this->callOpenAI($query),
            'anthropic'    => $this->callAnthropic($query),
            'openrouter'   => $this->callOpenRouter($query),
            'ollama'       => $this->callOllama($query),
            'huggingface'  => $this->callHuggingFace($query),
            'groq'         => $this->callGroq($query),
            'gemini'       => $this->callGemini($query),
            default        => throw new \RuntimeException("Unknown LLM driver: {$this->driver}"),
        };

        return $this->parseJsonResponse($raw);
    }

    // ─── Provider implementations ────────────────────────────────────────────

    private function callOpenAI(string $query): string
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
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                    ['role' => 'user',   'content' => $query],
                ],
                'temperature' => 0.1,
                'max_tokens'  => 256,
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);

        return $data['choices'][0]['message']['content'] ?? '';
    }

    private function callAnthropic(string $query): string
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
                'system'     => self::SYSTEM_PROMPT,
                'messages'   => [['role' => 'user', 'content' => $query]],
                'max_tokens' => 256,
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);

        return $data['content'][0]['text'] ?? '';
    }

    private function callOpenRouter(string $query): string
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
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                    ['role' => 'user',   'content' => $query],
                ],
                'temperature' => 0.1,
                'max_tokens'  => 256,
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);

        return $data['choices'][0]['message']['content'] ?? '';
    }

    private function callOllama(string $query): string
    {
        $url   = config('telescope-sarto.llm.ollama.url', 'http://localhost:11434');
        $model = config('telescope-sarto.llm.ollama.model', 'llama3');

        $response = $this->http->post("{$url}/api/chat", [
            'headers' => ['Content-Type' => 'application/json'],
            'json'    => [
                'model'    => $model,
                'stream'   => false,
                'messages' => [
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                    ['role' => 'user',   'content' => $query],
                ],
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);

        return $data['message']['content'] ?? '';
    }

    private function callHuggingFace(string $query): string
    {
        $key   = $this->apiKey ?? config('telescope-sarto.llm.huggingface.api_key');
        $model = config('telescope-sarto.llm.huggingface.model', 'mistralai/Mistral-7B-Instruct-v0.2');

        $prompt = self::SYSTEM_PROMPT . "\n\nUser query: {$query}\n\nJSON:";

        $response = $this->http->post("https://api-inference.huggingface.co/models/{$model}", [
            'headers' => array_filter([
                'Authorization' => $key ? "Bearer {$key}" : null,
                'Content-Type'  => 'application/json',
            ]),
            'json' => [
                'inputs'     => $prompt,
                'parameters' => ['max_new_tokens' => 256, 'temperature' => 0.1],
                'options'    => ['wait_for_model' => true],
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);

        // HF text-generation returns array of generated_text
        if (is_array($data) && isset($data[0]['generated_text'])) {
            return $data[0]['generated_text'];
        }

        return is_string($data) ? $data : '';
    }

    private function callGroq(string $query): string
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
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                    ['role' => 'user',   'content' => $query],
                ],
                'temperature' => 0.1,
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);
        return $data['choices'][0]['message']['content'] ?? '';
    }

    private function callGemini(string $query): string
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
                            'text' => self::SYSTEM_PROMPT . "\n\nUser query: {$query}\n\nJSON:",
                        ]],
                    ]],
                    'generationConfig' => ['temperature' => 0.1],
                ],
            ]
        );

        $data = json_decode($response->getBody()->getContents(), true);
        return $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
    }

    // ─── JSON extraction ─────────────────────────────────────────────────────

    /**
     * @throws \RuntimeException
     */
    private function parseJsonResponse(string $raw): array
    {
        // Strip markdown code blocks if present
        $clean = preg_replace('/^```(?:json)?\s*/m', '', $raw);
        $clean = preg_replace('/\s*```$/m', '', $clean ?? $raw);

        // Extract first JSON object
        if (preg_match('/\{.*\}/s', $clean ?? $raw, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return [
                    'cleaned_query' => $decoded['cleaned_query'] ?? '',
                    'filters'       => is_array($decoded['filters'] ?? null) ? $decoded['filters'] : [],
                    'exclude'       => is_array($decoded['exclude'] ?? null) ? $decoded['exclude'] : [],
                    'time_hint'     => $decoded['time_hint'] ?? null,
                ];
            }
        }

        throw new \RuntimeException('LLM returned non-JSON response: ' . substr($raw, 0, 200));
    }
}
