<?php

namespace DevSarto\TelescopeLens\Services\LLM;

use GuzzleHttp\Client;
use DevSarto\TelescopeLens\Contracts\LLMProvider;

class GeminiProvider implements LLMProvider
{
    public function __construct(
        private readonly ?string $apiKey,
        private readonly Client  $http,
    ) {}

    public function chat(string $system, string $user, int $maxTokens): string
    {
        $key   = $this->apiKey ?? config('telescope-lens.llm.gemini.api_key');
        $model = config('telescope-lens.llm.gemini.model', 'gemini-3.5-flash-lite');

        $response = $this->http->post(
            "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent",
            [
                'headers' => ['Content-Type' => 'application/json', 'x-goog-api-key' => (string) $key],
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

        // The answer can come after a part that holds the model's thoughts.
        return implode('', array_column(
            array_filter((array) ($data['candidates'][0]['content']['parts'] ?? []), fn ($part) => empty($part['thought'])),
            'text',
        ));
    }
}
