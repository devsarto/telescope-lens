<?php

namespace DevSarto\TelescopeLens\Services\LLM;

use GuzzleHttp\Client;
use DevSarto\TelescopeLens\Contracts\LLMProvider;

/**
 * Mistral AI chat completions provider.
 *
 * Uses the OpenAI-compatible /v1/chat/completions endpoint with
 * response_format: {type: "json_object"} for reliable structured output.
 *
 * @see https://docs.mistral.ai/api/#tag/chat
 */
class MistralProvider implements LLMProvider
{
    public function __construct(
        private readonly ?string $apiKey,
        private readonly Client  $http,
    ) {}

    public function chat(string $system, string $user, int $maxTokens): string
    {
        $key   = $this->apiKey ?? config('telescope-lens.llm.mistral.api_key');
        $model = config('telescope-lens.llm.mistral.model', 'mistral-small-latest');

        $response = $this->http->post('https://api.mistral.ai/v1/chat/completions', [
            'headers' => [
                'Authorization' => "Bearer {$key}",
                'Content-Type'  => 'application/json',
            ],
            'json' => [
                'model'           => $model,
                'messages'        => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user',   'content' => $user],
                ],
                'temperature'     => 0.1,
                'max_tokens'      => $maxTokens,
                'response_format' => ['type' => 'json_object'],
            ],
        ]);

        $data = json_decode($response->getBody()->getContents(), true);
        return $data['choices'][0]['message']['content'] ?? '';
    }
}
