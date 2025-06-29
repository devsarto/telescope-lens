<?php

namespace ShehabEltawel\TelescopeAI\Services;

use Illuminate\Support\Facades\Cache;
use GuzzleHttp\Client;

class Embedder
{
    protected string $model = 'sentence-transformers/all-MiniLM-L6-v2';
    protected ?string $apiKey;
    protected Client $http;

    public function __construct(?string $apiKey = null)
    {
        $this->apiKey = $apiKey;
        $this->http = new Client([
            'base_uri' => 'https://api-inference.huggingface.co/pipeline/feature-extraction/',
            'headers' => $apiKey ? [
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ] : [
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    /**
     * Embed text using all-MiniLM-L6-v2 (384-dim).
     */
    public function embed(string $text): array
    {
        $cacheKey = 'embed:' . md5($this->model . '|' . $text);
        return Cache::remember($cacheKey, 60 * 24, function () use ($text) {
            $response = $this->http->post($this->model, [
                'json' => [
                    'inputs' => $text,
                    'options' => ['wait_for_model' => true],
                ],
            ]);
            $result = json_decode($response->getBody()->getContents(), true);
            return $result[0] ?? [];
        });
    }

    /**
     * Embed a TelescopeEntry (type + JSON content).
     */
    public function embedEntry($entry): array
    {
        $text = $entry->type . ' ' . json_encode($entry->content ?? []);
        return $this->embed($text);
    }
}
