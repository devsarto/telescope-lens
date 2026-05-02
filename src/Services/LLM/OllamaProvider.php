<?php

namespace DevSarto\TelescopeLens\Services\LLM;

use GuzzleHttp\Client;
use DevSarto\TelescopeLens\Contracts\LLMProvider;

class OllamaProvider implements LLMProvider
{
    public function __construct(
        private readonly ?string $apiKey,
        private readonly Client  $http,
    ) {}

    public function chat(string $system, string $user, int $maxTokens): string
    {
        $url   = config('telescope-lens.llm.ollama.url', 'http://localhost:11434');
        $model = config('telescope-lens.llm.ollama.model', 'llama3');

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
}
