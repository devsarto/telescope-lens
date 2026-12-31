<?php

namespace DevSarto\TelescopeLens\Services;

use DevSarto\TelescopeLens\Support\LensLog;
use Illuminate\Support\Facades\Cache;
use GuzzleHttp\Client;
use DevSarto\TelescopeLens\Contracts\EmbedderContract;
use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use DevSarto\TelescopeLens\Support\EmbeddingModels;

class Embedder implements EmbedderContract
{
    protected string $provider;
    protected string $model;
    protected ?string $apiKey;
    protected ?Client $http = null;

    public function __construct(?string $provider = null, ?string $apiKey = null, private readonly Redactor $redactor = new Redactor())
    {
        $raw = $provider ?: config('telescope-lens.embedding.provider', 'auto');
        // Normalise 'huggingface' alias → internal 'hf_api'
        $this->provider = $raw === 'huggingface' ? 'hf_api' : $raw;
        $this->model = EmbeddingModels::modelFor($this->provider);
        $this->apiKey = $apiKey
            ?: match ($this->provider) {
                'openai'   => config('telescope-lens.embedding.openai_api_key'),
                'mistral'  => config('telescope-lens.embedding.mistral_api_key'),
                'jina'     => config('telescope-lens.embedding.jina_api_key'),
                'voyageai' => config('telescope-lens.embedding.voyage_api_key'),
                'cohere'   => config('telescope-lens.embedding.cohere_api_key'),
                default    => config('telescope-lens.embedding.hf_api_key'),
            };
    }

    private function getHttpClient(): Client
    {
        return $this->http ??= $this->makeHttpClient($this->provider);
    }

    private function makeHttpClient(string $provider): Client
    {
        $baseUri = match ($provider) {
            'ollama'   => config('telescope-lens.embedding.ollama_url', 'http://localhost:11434'),
            'custom'   => config('telescope-lens.embedding.custom_url', 'http://localhost:8080'),
            'openai'   => 'https://api.openai.com',
            'mistral'  => 'https://api.mistral.ai',
            'jina'     => 'https://api.jina.ai',
            'voyageai' => 'https://api.voyageai.com',
            'cohere'   => 'https://api.cohere.com',
            default    => 'https://router.huggingface.co',
        };

        $headers = ['Content-Type' => 'application/json'];

        if ($this->apiKey && ! in_array($provider, ['ollama', 'local', 'auto'], true)) {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }

        return new Client([
            'base_uri' => $baseUri,
            'timeout'  => 30,
            'headers'  => $headers,
        ]);
    }

    public function embed(string $text): array
    {
        // What leaves for a provider is masked here, whoever asks for the vector.
        $text     = $this->redactor->redact($text);
        $cacheKey = 'embed:' . md5($this->provider . '|' . $this->model . '|' . $text);
        return Cache::remember($cacheKey, config('telescope-lens.embedding.cache_ttl', 86400), function () use ($text) {
            return $this->generateEmbedding($text);
        });
    }

    protected function generateEmbedding(string $text): array
    {
        // Nothing is sent anywhere until a provider is chosen, whatever keys the app holds.
        if (in_array($this->provider, ['', 'none', 'off', 'disabled', 'null'], true)) {
            throw new \RuntimeException('No embedding provider is chosen (TELESCOPE_LENS_EMBEDDING_PROVIDER).');
        }

        if ($this->provider === 'auto') {
            return $this->embedWithAutoDetection($text);
        }
        
        return match($this->provider) {
            'local'    => $this->embedWithLocal($text),
            'hf_api'   => $this->embedWithHuggingFace($text),
            'ollama'   => $this->embedWithOllama($text),
            'openai'   => $this->embedWithOpenAI($text),
            'mistral'  => $this->embedWithOpenAICompatible($text, 'mistral'),
            'jina'     => $this->embedWithOpenAICompatible($text, 'jina'),
            'voyageai' => $this->embedWithVoyageAI($text),
            'cohere'   => $this->embedWithCohere($text),
            'custom'   => $this->embedWithCustom($text),
            default    => throw new \RuntimeException("Unknown embedding provider: {$this->provider}"),
        };
    }

    protected function embedWithAutoDetection(string $text): array
    {
        if ($this->isLocalAvailable()) {
            try {
                return $this->embedWithLocal($text);
            } catch (\Throwable $e) {
                LensLog::warning('Local embeddings failed, trying HF API', ['error' => $e->getMessage()]);
            }
        }
        
        if ($this->apiKey) {
            // Initialize HTTP client for HF API without mutating $this->provider
            if ($this->http === null) {
                $this->http = $this->makeHttpClient('hf_api');
            }
            return $this->embedWithHuggingFace($text);
        }
        
        throw new \RuntimeException(
            'No embedding provider available. Either: (1) Install Python+sentence-transformers, or (2) Set HF_TOKEN in .env'
        );
    }

    protected function isLocalAvailable(): bool
    {
        $pythonPath = config('telescope-lens.embedding.local_python_path', 'python3');
        $scriptPath = config('telescope-lens.embedding.local_script_path');
        
        if (!$scriptPath || !file_exists($scriptPath)) {
            return false;
        }
        
        $safePython = escapeshellcmd($pythonPath);
        exec("{$safePython} --version 2>&1", $output, $returnCode);
        return $returnCode === 0;
    }

    protected function embedWithLocal(string $text): array
    {
        $pythonPath = config('telescope-lens.embedding.local_python_path', 'python3');
        $scriptPath = config('telescope-lens.embedding.local_script_path');
        
        if (!file_exists($scriptPath)) {
            throw new \RuntimeException("Local embedding script not found at: $scriptPath");
        }
        
        $safePython  = escapeshellcmd($pythonPath);
        $escapedText = escapeshellarg($text);
        $command     = "{$safePython} " . escapeshellarg($scriptPath) . " {$escapedText} 2>&1";
        
        exec($command, $output, $returnCode);
        
        if ($returnCode !== 0) {
            throw new \RuntimeException('Local embedding failed: ' . implode("\n", $output));
        }
        
        $result = json_decode(implode('', $output), true);
        
        if (!is_array($result) || empty($result)) {
            throw new \RuntimeException('Local embedding returned invalid response');
        }
        
        return $result;
    }

    protected function embedWithHuggingFace(string $text): array
    {
        if (!$this->apiKey) {
            throw new \RuntimeException('HF_TOKEN is required for Hugging Face API');
        }
        
        try {
            // Use the correct HF router endpoint format
            $endpoint = "https://router.huggingface.co/hf-inference/models/{$this->model}/pipeline/feature-extraction";
            
            $response = $this->getHttpClient()->post($endpoint, [
                'json' => ['inputs' => $text],
            ]);
            
            $result = json_decode($response->getBody()->getContents(), true);
            
            if (is_array($result) && isset($result['error'])) {
                throw new \RuntimeException('HF API error: ' . $result['error']);
            }

            // If HF returns sentence embeddings directly
            if (is_array($result) && is_numeric($result[0] ?? null)) {
                return $result;
            }

            // If HF returns token embeddings (feature-extraction), mean-pool and normalize
            if (is_array($result) && isset($result[0]) && is_array($result[0]) && is_numeric($result[0][0] ?? null)) {
                return $this->meanPoolAndNormalize($result);
            }

            // If HF returns multiple sentences (batch), take first then pool/normalize
            if (is_array($result) && isset($result[0]) && is_array($result[0]) && isset($result[0][0]) && is_array($result[0][0])) {
                return $this->meanPoolAndNormalize($result[0]);
            }
            
            throw new \RuntimeException('HF API returned invalid response: ' . json_encode($result));
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 401) {
                throw new \RuntimeException('Invalid HF_TOKEN. Get one from https://huggingface.co/settings/tokens', 0, $e);
            }
            throw new \RuntimeException('HF API request failed: ' . $e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            LensLog::error('HF embedding failed', [
                'error' => $e->getMessage(),
                'model' => $this->model,
            ]);
            throw new \RuntimeException('HF embedding failed: ' . $e->getMessage(), 0, $e);
        }
    }

    protected function embedWithOllama(string $text): array
    {
        try {
            $response = $this->getHttpClient()->post('/api/embeddings', [
                'json' => [
                    'model' => $this->model,
                    'prompt' => $text,
                ],
            ]);
            
            $result = json_decode($response->getBody()->getContents(), true);
            
            if (isset($result['embedding']) && is_array($result['embedding'])) {
                return $result['embedding'];
            }
            
            throw new \RuntimeException('Ollama returned invalid response');
        } catch (\Throwable $e) {
            throw new \RuntimeException('Ollama embedding failed: ' . $e->getMessage(), 0, $e);
        }
    }

    protected function embedWithCustom(string $text): array
    {
        // OpenAI-compatible /v1/embeddings endpoint.
        // Services like Together AI, Jina, Mistral (self-hosted), etc. all use this format.
        try {
            $response = $this->getHttpClient()->post('/v1/embeddings', [
                'json' => [
                    'input' => $text,
                    'model' => $this->model,
                ],
            ]);

            $result = json_decode($response->getBody()->getContents(), true);

            if (isset($result['data'][0]['embedding']) && is_array($result['data'][0]['embedding'])) {
                return $result['data'][0]['embedding'];
            }

            throw new \RuntimeException('Custom API returned invalid response: ' . json_encode($result));
        } catch (\Throwable $e) {
            throw new \RuntimeException('Custom embedding failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * OpenAI embeddings API.
     */
    protected function embedWithOpenAI(string $text): array
    {
        if (! $this->apiKey) {
            throw new \RuntimeException('OPENAI_API_KEY is required for OpenAI embeddings');
        }

        try {
            $response = $this->getHttpClient()->post('/v1/embeddings', [
                'json' => [
                    'input' => $text,
                    'model' => $this->model,
                ],
            ]);

            $result = json_decode($response->getBody()->getContents(), true);

            if (isset($result['data'][0]['embedding']) && is_array($result['data'][0]['embedding'])) {
                return $result['data'][0]['embedding'];
            }

            throw new \RuntimeException('OpenAI embeddings API returned invalid response');
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            if ($e->getResponse() && $e->getResponse()->getStatusCode() === 401) {
                throw new \RuntimeException('Invalid OPENAI_API_KEY', 0, $e);
            }
            throw new \RuntimeException('OpenAI embedding failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * OpenAI-compatible providers: Mistral, Jina AI.
     * All use the same /v1/embeddings endpoint + data[0].embedding response shape.
     */
    protected function embedWithOpenAICompatible(string $text, string $provider): string|array
    {
        if (! $this->apiKey) {
            $envVar = match ($provider) {
                'mistral' => 'MISTRAL_API_KEY',
                'jina'    => 'JINA_API_KEY',
                default   => strtoupper($provider) . '_API_KEY',
            };
            throw new \RuntimeException("{$envVar} is required for {$provider} embeddings");
        }

        try {
            // Build a fresh client pointing to the correct base URI for this provider
            $client = $this->makeHttpClient($provider);
            $response = $client->post('/v1/embeddings', [
                'json' => [
                    'input' => $text,
                    'model' => $this->model,
                ],
            ]);

            $result = json_decode($response->getBody()->getContents(), true);

            if (isset($result['data'][0]['embedding']) && is_array($result['data'][0]['embedding'])) {
                return $result['data'][0]['embedding'];
            }

            throw new \RuntimeException(ucfirst($provider) . ' embeddings API returned invalid response');
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            if ($e->getResponse() && $e->getResponse()->getStatusCode() === 401) {
                throw new \RuntimeException('Invalid API key for ' . $provider, 0, $e);
            }
            throw new \RuntimeException(ucfirst($provider) . ' embedding failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Voyage AI embeddings — https://www.voyageai.com
     * Endpoint: POST /v1/embeddings, input is an array of strings.
     */
    protected function embedWithVoyageAI(string $text): array
    {
        if (! $this->apiKey) {
            throw new \RuntimeException('VOYAGE_API_KEY is required for Voyage AI embeddings');
        }

        try {
            $response = $this->getHttpClient()->post('/v1/embeddings', [
                'json' => [
                    'input' => [$text],
                    'model' => $this->model,
                ],
            ]);

            $result = json_decode($response->getBody()->getContents(), true);

            if (isset($result['data'][0]['embedding']) && is_array($result['data'][0]['embedding'])) {
                return $result['data'][0]['embedding'];
            }

            throw new \RuntimeException('Voyage AI returned invalid response');
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            if ($e->getResponse() && $e->getResponse()->getStatusCode() === 401) {
                throw new \RuntimeException('Invalid VOYAGE_API_KEY', 0, $e);
            }
            throw new \RuntimeException('Voyage AI embedding failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Cohere embeddings — https://docs.cohere.com/reference/embed
     * Uses v2 API: POST /v2/embed, texts is array, embedding_types specifies float.
     */
    protected function embedWithCohere(string $text): array
    {
        if (! $this->apiKey) {
            throw new \RuntimeException('COHERE_API_KEY is required for Cohere embeddings');
        }

        try {
            $response = $this->getHttpClient()->post('/v2/embed', [
                'json' => [
                    'texts'            => [$text],
                    'model'            => $this->model,
                    'input_type'       => 'search_document',
                    'embedding_types'  => ['float'],
                ],
            ]);

            $result = json_decode($response->getBody()->getContents(), true);

            // v2 response: {"id":..., "embeddings": {"float": [[...]], ...}}
            if (isset($result['embeddings']['float'][0]) && is_array($result['embeddings']['float'][0])) {
                return $result['embeddings']['float'][0];
            }

            throw new \RuntimeException('Cohere returned invalid response: ' . json_encode($result));
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            if ($e->getResponse() && $e->getResponse()->getStatusCode() === 401) {
                throw new \RuntimeException('Invalid COHERE_API_KEY', 0, $e);
            }
            throw new \RuntimeException('Cohere embedding failed: ' . $e->getMessage(), 0, $e);
        }
    }

    protected function meanPoolAndNormalize(array $tokenEmbeddings): array
    {
        $tokenCount = count($tokenEmbeddings);
        if ($tokenCount === 0) {
            throw new \RuntimeException('HF API returned empty embeddings');
        }

        $dim = count($tokenEmbeddings[0]);
        $sum = array_fill(0, $dim, 0.0);

        foreach ($tokenEmbeddings as $token) {
            for ($i = 0; $i < $dim; $i++) {
                $sum[$i] += (float) ($token[$i] ?? 0.0);
            }
        }

        $mean = array_map(fn ($v) => $v / $tokenCount, $sum);
        $norm = sqrt(array_reduce($mean, fn ($acc, $v) => $acc + ($v * $v), 0.0));

        if ($norm > 0) {
            return array_map(fn ($v) => $v / $norm, $mean);
        }

        return $mean;
    }
}
