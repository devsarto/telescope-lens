<?php

namespace DevSarto\TelescopeLens\Services;

use DevSarto\TelescopeLens\Support\LensLog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use DevSarto\TelescopeLens\Contracts\PreparesVectorStore;
use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Dtos\VectorPoint;
use DevSarto\TelescopeLens\Support\EmbeddingModels;

/** Qdrant HTTP client implementing the VectorStore contract. */
class QdrantService implements VectorStore, PreparesVectorStore
{
    protected Client $client;

    /** @param string|null $apiKey API key for Qdrant Cloud; omit for self-hosted. */
    public function __construct(
        string $host = 'localhost',
        int $port = 6333,
        ?string $apiKey = null,
        string $scheme = 'http',
        protected string $collection = 'telescope_entries',
    ) {
        $headers = ['Content-Type' => 'application/json'];
        if ($apiKey) {
            $headers['api-key'] = $apiKey;
        }
        $this->client = new Client([
            'base_uri' => "{$scheme}://{$host}:{$port}",
            'timeout'  => 5.0,
            'headers'  => $headers,
        ]);
    }

    /** As configured: QDRANT_URL (port 6333 when it names none), QDRANT_API_KEY, QDRANT_COLLECTION. */
    public static function fromConfig(): self
    {
        $url = parse_url((string) config('telescope-lens.qdrant.url')) ?: [];

        return new self(
            $url['host'] ?? 'localhost',
            $url['port'] ?? 6333,
            config('telescope-lens.qdrant.api_key') ?: null,
            $url['scheme'] ?? 'http',
            config('telescope-lens.qdrant.collection') ?: 'telescope_entries',
        );
    }

    public function prepare(): void
    {
        $stored = $this->storedDimensions();

        if ($stored === null) {
            $this->createCollection();
        } elseif ($stored !== EmbeddingModels::dimensions()) {
            throw EmbeddingModels::mismatch($stored);
        }
    }

    /** The length of the vectors the collection takes, or null when there is no collection. */
    private function storedDimensions(): ?int
    {
        try {
            $info = $this->requestWithRetry('GET', "/collections/{$this->collection}", [], true);
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                return null;
            }

            throw $e;
        }

        return (int) ($info['result']['config']['params']['vectors']['size'] ?? 0);
    }

    /** Creates the collection and payload field indexes. 409 (already exists) is treated as success. */
    public function createCollection(): bool
    {
        $body = [
            'vectors' => [
                'size'     => EmbeddingModels::dimensions(),
                'distance' => 'Cosine',
            ],
        ];
        try {
            $created = $this->requestWithRetry('PUT', "/collections/{$this->collection}", [RequestOptions::JSON => $body]);
        } catch (ClientException $e) {
            // 409 = collection already exists — that is the desired post-state.
            if ($e->getResponse() && $e->getResponse()->getStatusCode() === 409) {
                $created = true;
            } else {
                throw $e;
            }
        }

        $payloadIndexes = [
            'uuid'                    => 'keyword',
            'type'                    => 'keyword',
            'batch_id'                => 'keyword',
            'family_hash'             => 'keyword',
            'should_display_on_index' => 'bool',
            'created_at'              => 'datetime',
        ];
        foreach ($payloadIndexes as $field => $schema) {
            try {
                $this->requestWithRetry('PUT', "/collections/{$this->collection}/index", [
                    RequestOptions::JSON => ['field_name' => $field, 'field_schema' => $schema],
                ]);
            } catch (\Throwable $e) {
                LensLog::warning('Qdrant failed to create payload index', [
                    'field'     => $field,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $created;
    }

    public function upsertEntry(string $uuid, array $vector, array $payload): bool
    {
        $this->validatePayload($payload);
        $body = [
            'points' => [[
                'id' => $uuid,
                'vector' => $vector,
                'payload' => $this->qdrantPayload($uuid, $payload),
            ]],
        ];
        return $this->requestWithRetry('PUT', "/collections/{$this->collection}/points", [RequestOptions::JSON => $body]);
    }
    
    /** @param VectorPoint[] $points */
    public function upsertBatch(array $points): bool
    {
        $body = ['points' => []];
        
        foreach ($points as $point) {
            $this->validatePayload($point->payload);
            $body['points'][] = [
                'id'      => $point->uuid,
                'vector'  => $point->vector,
                'payload' => $this->qdrantPayload($point->uuid, $point->payload),
            ];
        }

        return $this->requestWithRetry(
            'PUT', 
            "/collections/{$this->collection}/points", 
            [RequestOptions::JSON => $body]
        );
    }

    /** ANN search; returns matched UUIDs/batch IDs ranked by cosine similarity. */
    public function search(array $vector, array $filters = [], array $exclude = [], int $limit = 20): array
    {
        $body = [
            'vector' => $vector,
            'limit'  => $limit,
        ];

        $must    = [];
        $mustNot = [];

        foreach ($filters as $k => $v) {
            $must[] = ['key' => $k, 'match' => ['value' => $v]];
        }

        foreach ($exclude as $k => $v) {
            $mustNot[] = is_int($k)
                ? ['key' => 'type', 'match' => ['value' => $v]]
                : ['key' => $k, 'match' => ['value' => $v]];
        }

        if ($must || $mustNot) {
            $body['filter'] = array_filter([
                'must'     => $must ?: null,
                'must_not' => $mustNot ?: null,
            ]);
        }

        $result = $this->requestWithRetry('POST', "/collections/{$this->collection}/points/search", [RequestOptions::JSON => $body], true);
        return array_map(fn($hit) => $hit['id'] ?? null, $result['result'] ?? []);
    }

    /** Search restricted to entries with should_display_on_index=true. */
    public function searchIndexableEntries(array $vector, array $filters = [], array $exclude = [], int $limit = 20): array
    {
        $filters['should_display_on_index'] = true;

        return $this->search($vector, $filters, $exclude, $limit);
    }

    /**
     * Prune all but the N most recent entries (by created_at).
     * Returns the number of deleted points.
     */
    public function pruneKeepRecent(int $keep): int
    {
        $result = $this->requestWithRetry('POST', "/collections/{$this->collection}/points/scroll", [
            RequestOptions::JSON => [
                'limit' => 10000,
                'with_payload' => ['created_at'],
                'order_by' => ['key' => 'created_at', 'direction' => 'desc'],
            ]
        ], true);
        $points = $result['result']['points'] ?? [];
        if (count($points) <= $keep) return 0;
        $toDelete = array_slice($points, $keep);
        $ids = array_column($toDelete, 'id');
        if (!$ids) return 0;
        $this->requestWithRetry('POST', "/collections/{$this->collection}/points/delete", [
            RequestOptions::JSON => ['points' => $ids]
        ]);
        return count($ids);
    }

    /**
     * Prune all entries before a given date (YYYY-MM-DD or ISO8601).
     * Returns the number of deleted points.
     */
    public function pruneBefore(string $before): int
    {
        $filter = [
            'must' => [[
                'key' => 'created_at',
                'range' => ['lt' => $before],
            ]],
        ];
        $result = $this->requestWithRetry('POST', "/collections/{$this->collection}/points/scroll", [
            RequestOptions::JSON => [
                'limit' => 10000,
                'with_payload' => false,
                'filter' => $filter,
            ]
        ], true);
        $points = $result['result']['points'] ?? [];
        $ids = array_column($points, 'id');
        if (!$ids) return 0;
        $this->requestWithRetry('POST', "/collections/{$this->collection}/points/delete", [
            RequestOptions::JSON => ['points' => $ids]
        ]);
        return count($ids);
    }

    /**
     * Drop and recreate the Qdrant collection using the current configured dimensions.
     * All existing vectors are permanently deleted. Use when switching embedding models/providers.
     */
    public function reset(): bool
    {
        try {
            $this->requestWithRetry('DELETE', "/collections/{$this->collection}");
        } catch (\Throwable) {
            // 404 means the collection doesn't exist yet — that's fine
        }

        return $this->createCollection();
    }

    /** HTTP request with exponential-like retry. Returns decoded JSON when $returnJson, true on plain success. */
    protected function requestWithRetry(string $method, string $uri, array $options = [], bool $returnJson = false, int $retries = 3)
    {
        $attempts = 0;
        do {
            try {
                $response = $this->client->request($method, $uri, $options);
                if ($returnJson) {
                    return json_decode($response->getBody()->getContents(), true);
                }
                return true;
            } catch (ClientException $e) {
                throw $e; // refused as it is (no such collection, wrong key): asking again changes nothing
            } catch (GuzzleException $e) {
                $attempts++;
                usleep(200000); // 200ms
                if ($attempts >= $retries) {
                    throw $e;
                }
                LensLog::warning("Qdrant request failed (attempt {$attempts}/{$retries}): " . $e->getMessage());
            }
        } while ($attempts < $retries);
        return false;
    }

    protected function validatePayload(array $payload): void
    {
        if (!isset($payload['type'], $payload['created_at'])) {
            throw new \InvalidArgumentException('Payload must contain type and created_at fields.');
        }
    }

    /**
     * Qdrant may be hosted outside the app network, so payloads intentionally
     * exclude content/search_text and user-derived fields. Full hydration and
     * exact filters are re-applied against Telescope SQL storage after ANN.
     */
    protected function qdrantPayload(string $uuid, array $payload): array
    {
        return array_filter([
            'uuid'                    => $uuid,
            'type'                    => $payload['type'] ?? null,
            'batch_id'                => $payload['batch_id'] ?? null,
            'family_hash'             => $payload['family_hash'] ?? null,
            'created_at'              => $payload['created_at'] ?? null,
            'should_display_on_index' => (bool) ($payload['should_display_on_index'] ?? true),
        ], fn ($value) => $value !== null);
    }
}
