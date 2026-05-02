<?php

namespace DevSarto\TelescopeLens\Services\LLM;

use GuzzleHttp\Client;
use DevSarto\TelescopeLens\Contracts\LLMProvider;

class OpenRouterProvider implements LLMProvider
{
    public function __construct(
        private readonly ?string $apiKey,
        private readonly Client  $http,
    ) {}

    public function chat(string $system, string $user, int $maxTokens): string
    {
        $key   = $this->apiKey ?? config('telescope-lens.llm.openrouter.api_key');
        $model = config('telescope-lens.llm.openrouter.model', 'mistralai/mistral-7b-instruct');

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
}
