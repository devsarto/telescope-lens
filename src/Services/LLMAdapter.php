<?php

namespace ShehabEltawel\TelescopeAI\Services;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;
// use LlamaPHP;

/**
 * @property null|object $llama Llama model instance if local mode
 */
class LLMAdapter
{
    protected string $mode; // 'local' or 'cloud'
    protected ?object $llama = null;
    protected ?Client $http = null;
    protected ?string $apiKey = null;

    /**
     * @param string|null $mode
     * @param string|null $apiKey
     */
    public function __construct(?string $mode = null, ?string $apiKey = null)
    {
        $this->mode = $mode ?: config('telescope-ai.llm.driver', 'cloud');
        $this->apiKey = $apiKey ?: config('telescope-ai.llm.hf_api_key');
        if ($this->mode === 'local') {
            $modelPath = config('telescope-ai.llm.local_model', storage_path('models/telescope-mistral.gguf'));
            if (class_exists('LlamaPHP')) {
                $this->llama = new \LlamaPHP($modelPath);
            } else {
                throw new \RuntimeException('llama-cpp-php is not installed or autoloaded.');
            }
        } else {
            $this->http = new Client([
                'base_uri' => 'https://api-inference.huggingface.co/models/' . config('telescope-ai.llm.hf_model', 'mistralai/Mistral-7B-Instruct-v0.2'),
                'headers' => $this->apiKey ? [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'Content-Type' => 'application/json',
                ] : [
                    'Content-Type' => 'application/json',
                ],
            ]);
        }
    }

    /**
     * Given a query, return structured filters (e.g. ["type" => "job", "status" => "failed"])
     * Uses LLM and caches the result for 1 hour.
     *
     * @param string $query
     * @return array<string, string> Filter array
     * @throws \RuntimeException|\GuzzleHttp\Exception\GuzzleException
     */
    public function queryToFilters(string $query): array
    {
        $cacheKey = 'llm:filters:' . md5($query . $this->mode);
        return Cache::remember($cacheKey, 3600, function () use ($query) {
            $prompt = "Convert this search query to a JSON filter for Telescope logs: '$query'. Example output: {\"type\":\"job\",\"status\":\"failed\"}";
            if ($this->mode === 'local' && $this->llama) {
                $result = method_exists($this->llama, 'prompt') ? $this->llama->prompt($prompt) : '';
                if (!$result) {
                    throw new \RuntimeException('Local Llama model did not return a result.');
                }
            } else {
                $response = $this->http->post('', [
                    'json' => [
                        'inputs' => $prompt,
                        'parameters' => [
                            'max_new_tokens' => 128,
                            'temperature' => 0.2,
                        ],
                        'options' => ['wait_for_model' => true],
                    ],
                ]);
                if ($response->getStatusCode() !== 200) {
                    throw new \RuntimeException('LLM API error: ' . $response->getStatusCode());
                }
                $result = $response->getBody()->getContents();
                if (!$result) {
                    throw new \RuntimeException('LLM API returned empty response.');
                }
            }
            $json = $this->extractJson($result);
            return is_array($json) ? $json : [];
        });
    }

    /**
     * Extract JSON from LLM output.
     *
     * @param string $text
     * @return array<string, string>|null
     */
    protected function extractJson(string $text): ?array
    {
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $json = json_decode($m[0], true);
            if (is_array($json)) {
                return $json;
            }
        }
        return null;
    }
}
