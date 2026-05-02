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
        $model = config('telescope-lens.llm.huggingface.model', 'mistralai/Mistral-7B-Instruct-v0.2');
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
}
