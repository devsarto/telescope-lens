<?php

namespace DevSarto\TelescopeLens\Services\LLM;

use GuzzleHttp\Client;
use DevSarto\TelescopeLens\Contracts\LLMProvider;

class HuggingFaceProvider implements LLMProvider
{
    public function __construct(
        private readonly ?string $apiKey,
        private readonly Client  $http,
    ) {}

    public function chat(string $system, string $user, int $maxTokens): string
    {
        $key   = $this->apiKey ?? config('telescope-lens.llm.huggingface.api_key');
        $model = config('telescope-lens.llm.huggingface.model', 'meta-llama/Llama-3.1-8B-Instruct');

        $response = $this->http->post('https://router.huggingface.co/v1/chat/completions', [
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
