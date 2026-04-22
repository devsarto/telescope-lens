<?php

namespace DevSarto\TelescopeSarto\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use DevSarto\TelescopeSarto\Contracts\VectorStore;

class QdrantService implements VectorStore
{
    protected Client $client;
    protected string $collection = 'telescope_entries';
    protected string $host;
    protected int $port;

    /**
     * @param string $host
     * @param int $port
     * @param string|null $apiKey Optional API key for hosted Qdrant (e.g. Qdrant Cloud)
     */
    public function __construct(string $host = 'localhost', int $port = 6333, ?string $apiKey = null)
    {
        $this->host = $host;
        $this->port = $port;
        $headers = ['Content-Type' => 'application/json'];
        if ($apiKey) {
            $headers['api-key'] = $apiKey;
        }
        $this->client = new Client([
            'base_uri' => "http://{$host}:{$port}",
            'timeout'  => 5.0,
            'headers'  => $headers,
        ]);
    }

    /**
     * Create the Qdrant collection for Telescope entries.
     *
     * @return bool
     * @throws GuzzleException
     */
    public function createCollection(): bool
    {
        $body = [
            'vectors' => [
                'size' => 384,
                'distance' => 'Cosine',
            ],
            'payload_schema' => [
                'type' => 'keyword',
                'content' => 'text',
                'created_at' => 'datetime',
            ],
        ];
        return $this->requestWithRetry('PUT', "/collections/{$this->collection}", [RequestOptions::JSON => $body]);
    }

    /**
     * Upsert a single entry.
     *
     * @param string $uuid
     * @param array $vector
     * @param array{type: string, content: string, created_at: string} $payload
     * @return bool
     * @throws GuzzleException
     */
    public function upsertEntry(string $uuid, array $vector, array $payload): bool
    {
        $this->validatePayload($payload);
        $body = [
            'points' => [[
                'id' => $uuid,
                'vector' => $vector,
                'payload' => $payload,
            ]],
        ];
        return $this->requestWithRetry('PUT', "/collections/{$this->collection}/points", [RequestOptions::JSON => $body]);
    }
    
    /**
     * Upsert a batch of entries.
     *
     * @param array<int, array{uuid: string, vector: array, payload: array{type: string, content: string, created_at: string}}>
     * @return bool
     * @throws GuzzleException
     */
    public function upsertBatch(array $points): bool
    {
        $body = ['points' => []];
        
        foreach ($points as $point) {
            $this->validatePayload($point['payload']);
            $body['points'][] = [
                'id' => $point['uuid'],
                'vector' => $point['vector'],
                'payload' => $point['payload']
            ];
        }

        return $this->requestWithRetry(
            'PUT', 
            "/collections/{$this->collection}/points", 
            [RequestOptions::JSON => $body]
        );
    }

    /**
     * Search for entries by vector and filters.
     *
     * @param array $vector
     * @param array<string, string> $filters
     * @param array<string, string> $exclude  must_not conditions
     * @return array<int, string> UUIDs
     * @throws GuzzleException
     */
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
            $mustNot[] = ['key' => $k, 'match' => ['value' => $v]];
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

    /**
     * Search only entries marked as displayable on the index (should_display_on_index=true).
     *
     * @param array $vector
     * @param array $filters Additional Qdrant must-filters
     * @param array $exclude must_not conditions
     * @return array<int, string> UUIDs
     */
    public function searchIndexableEntries(array $vector, array $filters = [], array $exclude = [], int $limit = 20): array
    {
        $filters['should_display_on_index'] = true;

        return $this->search($vector, $filters, $exclude, $limit);
    }

    /**
     * Fetch all Qdrant points sharing the same family_hash via scroll.
     *
     * @param string $familyHash
     * @param int    $limit
     * @return array<int, string> UUIDs
     */
    public function searchByFamilyHash(string $familyHash, int $limit = 100): array
    {
        $body = [
            'limit'        => $limit,
            'with_payload' => false,
            'filter'       => [
                'must' => [[
                    'key'   => 'family_hash',
                    'match' => ['value' => $familyHash],
                ]],
            ],
        ];

        $result = $this->requestWithRetry('POST', "/collections/{$this->collection}/points/scroll", [RequestOptions::JSON => $body], true);

        return array_column($result['result']['points'] ?? [], 'id');
    }

    /**
     * Fetch all Qdrant points sharing the same batch_id via scroll.
     *
     * @param string $batchId
     * @param int    $limit
     * @return array<int, string> UUIDs
     */
    public function searchByBatchId(string $batchId, int $limit = 100): array
    {
        $body = [
            'limit'        => $limit,
            'with_payload' => false,
            'filter'       => [
                'must' => [[
                    'key'   => 'batch_id',
                    'match' => ['value' => $batchId],
                ]],
            ],
        ];

        $result = $this->requestWithRetry('POST', "/collections/{$this->collection}/points/scroll", [RequestOptions::JSON => $body], true);

        return array_column($result['result']['points'] ?? [], 'id');
    }

    /**
     * Prune all but the N most recent entries (by created_at).
     * Returns the number of deleted points.
     */
    public function pruneKeepRecent(int $keep): int
    {
        // 1. Get all point IDs sorted by created_at descending
        $result = $this->requestWithRetry('POST', "/collections/{$this->collection}/points/scroll", [
            RequestOptions::JSON => [
                'limit' => 10000, // adjust as needed
                'with_payload' => ['created_at'],
                'order_by' => [['key' => 'created_at', 'direction' => 'desc']],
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
        // Qdrant expects RFC3339/ISO8601 timestamps
        $filter = [
            'must' => [[
                'key' => 'created_at',
                'range' => ['lt' => $before],
            ]],
        ];
        // 1. Find all matching point IDs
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
     * Make a request with retry logic. Logs errors on each retry.
     *
     * @param string $method
     * @param string $uri
     * @param array $options
     * @param bool $returnJson
     * @param int $retries
     * @return mixed
     * @throws GuzzleException
     */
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
            } catch (GuzzleException $e) {
                $attempts++;
                // Log error for observability
                if (function_exists('logger')) {
                    logger()->warning("QdrantService request failed (attempt $attempts/$retries): " . $e->getMessage());
                }
                if ($attempts >= $retries) {
                    throw $e;
                }
                usleep(200000); // 200ms
            }
        } while ($attempts < $retries);
        return false;
    }

    /**
     * @param array{type: string, content: string, created_at: string} $payload
     * @return void
     */
    protected function validatePayload(array $payload): void
    {
        if (!isset($payload['type'], $payload['content'], $payload['created_at'])) {
            throw new \InvalidArgumentException('Payload must contain type, content, and created_at fields.');
        }
    }
}
