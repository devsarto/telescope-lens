<?php

namespace DevSarto\TelescopeSarto\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use GuzzleHttp\Client;

class Embedder
{
    protected string $provider;
    protected string $model;
    protected ?string $apiKey;
    protected ?Client $http = null;

    public function __construct(?string $provider = null, ?string $apiKey = null)
    {
        $raw = $provider ?: config('telescope-sarto.embedding.provider', 'auto');
        // Normalise 'huggingface' alias → internal 'hf_api'
        $this->provider = $raw === 'huggingface' ? 'hf_api' : $raw;
        $this->model = config('telescope-sarto.embedding.model', 'sentence-transformers/all-MiniLM-L6-v2');
        $this->apiKey = $apiKey ?: config('telescope-sarto.embedding.hf_api_key') ?: env('HF_TOKEN');

        if (in_array($this->provider, ['hf_api', 'custom', 'ollama'])) {
            $this->initializeHttpClient();
        }
    }

    protected function initializeHttpClient(): void
    {
        $baseUri = match($this->provider) {
            'ollama' => config('telescope-sarto.embedding.ollama_url', 'http://localhost:11434'),
            'custom' => config('telescope-sarto.embedding.custom_url', 'http://localhost:8080'),
            default => config('telescope-sarto.embedding.base_uri', 'https://api-inference.huggingface.co/models/'),
        };
        
        $this->http = new Client([
            'base_uri' => $baseUri,
            'timeout' => 30,
            'headers' => array_filter([
                'Authorization' => ($this->provider === 'hf_api' && $this->apiKey) ? 'Bearer ' . $this->apiKey : null,
                'Content-Type' => 'application/json',
            ]),
        ]);
    }

    public function embed(string $text): array
    {
        $cacheKey = 'embed:' . md5($this->provider . '|' . $this->model . '|' . $text);
        return Cache::remember($cacheKey, config('telescope-sarto.embedding.cache_ttl', 86400), function () use ($text) {
            return $this->generateEmbedding($text);
        });
    }

    protected function generateEmbedding(string $text): array
    {
        if ($this->provider === 'auto') {
            return $this->embedWithAutoDetection($text);
        }
        
        return match($this->provider) {
            'local' => $this->embedWithLocal($text),
            'hf_api' => $this->embedWithHuggingFace($text),
            'ollama' => $this->embedWithOllama($text),
            'custom' => $this->embedWithCustom($text),
            default => throw new \RuntimeException("Unknown embedding provider: {$this->provider}"),
        };
    }

    protected function embedWithAutoDetection(string $text): array
    {
        if ($this->isLocalAvailable()) {
            try {
                Log::info('TelescopeSarto: Using local Python embeddings');
                return $this->embedWithLocal($text);
            } catch (\Throwable $e) {
                Log::warning('TelescopeSarto: Local embeddings failed, trying HF API', ['error' => $e->getMessage()]);
            }
        }
        
        if ($this->apiKey) {
            Log::info('TelescopeSarto: Using HF API embeddings');
            $this->provider = 'hf_api';
            $this->initializeHttpClient();
            return $this->embedWithHuggingFace($text);
        }
        
        throw new \RuntimeException(
            'No embedding provider available. Either: (1) Install Python+sentence-transformers, or (2) Set HF_TOKEN in .env'
        );
    }

    protected function isLocalAvailable(): bool
    {
        $pythonPath = config('telescope-sarto.embedding.local_python_path', 'python3');
        $scriptPath = config('telescope-sarto.embedding.local_script_path');
        
        if (!$scriptPath || !file_exists($scriptPath)) {
            return false;
        }
        
        exec("$pythonPath --version 2>&1", $output, $returnCode);
        return $returnCode === 0;
    }

    protected function embedWithLocal(string $text): array
    {
        $pythonPath = config('telescope-sarto.embedding.local_python_path', 'python3');
        $scriptPath = config('telescope-sarto.embedding.local_script_path');
        
        if (!file_exists($scriptPath)) {
            throw new \RuntimeException("Local embedding script not found at: $scriptPath");
        }
        
        $escapedText = escapeshellarg($text);
        $command = "$pythonPath " . escapeshellarg($scriptPath) . " $escapedText 2>&1";
        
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
            Log::info('TelescopeSarto: Requesting HF embedding', [
                'model' => $this->model,
                'text_length' => strlen($text)
            ]);
            
            // Use the correct HF router endpoint format
            $endpoint = "https://router.huggingface.co/hf-inference/models/{$this->model}/pipeline/feature-extraction";
            
            $response = $this->http->post($endpoint, [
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
            Log::error('TelescopeSarto: HF embedding failed', [
                'error' => $e->getMessage(),
                'model' => $this->model,
            ]);
            throw new \RuntimeException('HF embedding failed: ' . $e->getMessage(), 0, $e);
        }
    }

    protected function embedWithOllama(string $text): array
    {
        $model = config('telescope-sarto.embedding.ollama_model', 'nomic-embed-text');
        
        try {
            $response = $this->http->post('/api/embeddings', [
                'json' => [
                    'model' => $model,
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
        try {
            $response = $this->http->post('/embed', [
                'json' => ['text' => $text],
            ]);
            
            $result = json_decode($response->getBody()->getContents(), true);
            
            if (isset($result['embedding']) && is_array($result['embedding'])) {
                return $result['embedding'];
            } elseif (is_array($result) && is_numeric($result[0] ?? null)) {
                return $result;
            }
            
            throw new \RuntimeException('Custom API returned invalid response');
        } catch (\Throwable $e) {
            throw new \RuntimeException('Custom embedding failed: ' . $e->getMessage(), 0, $e);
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
