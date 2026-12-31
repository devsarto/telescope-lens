<?php

namespace DevSarto\TelescopeLens\Services\LLM;

use GuzzleHttp\Client;
use DevSarto\TelescopeLens\Contracts\LLMProvider;

class AnthropicProvider implements LLMProvider
{
    public function __construct(
        private readonly ?string $apiKey,
        private readonly Client  $http,
    ) {}

    public function chat(string $system, string $user, int $maxTokens): string
    {
        $key   = $this->apiKey ?? config('telescope-lens.llm.anthropic.api_key');
        $model = config('telescope-lens.llm.anthropic.model', 'claude-haiku-5-5');

        $response = $this->http->post('https://api.anthropic.com/v1/messages', [
            'headers' => [
                'x-api-key'         => (string) $key,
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

        // The answer can come after thinking blocks.
        return implode('', array_column(
            array_filter((array) ($data['content'] ?? []), fn ($block) => ($block['type'] ?? '') === 'text'),
            'text',
        ));
    }
}
