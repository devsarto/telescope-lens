<?php

namespace ShehabEltawel\TelescopeAI\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

class QdrantService
{
    protected Client $client;
    protected string $collection = 'telescope_entries';
    protected string $host;
    protected int $port;

    /**
     * @param string $host
     * @param int $port
     */
    public function __construct(string $host = 'localhost', int $port = 6333)
    {
        $this->host = $host;
        $this->port = $port;
        $this->client = new Client([
            'base_uri' => "http://{$host}:{$port}",
            'timeout' => 5.0,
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
     * @return array<int, string> UUIDs
     * @throws GuzzleException
     */
    public function search(array $vector, array $filters = []): array
    {
        $body = [
            'vector' => $vector,
            'limit' => 10,
        ];
        if (!empty($filters)) {
            $body['filter'] = [
                'must' => array_map(fn($k, $v) => [
                    'key' => $k,
                    'match' => ['value' => $v],
                ], array_keys($filters), $filters),
            ];
        }
        $result = $this->requestWithRetry('POST', "/collections/{$this->collection}/points/search", [RequestOptions::JSON => $body], true);
        return array_map(fn($hit) => $hit['id'] ?? null, $result['result'] ?? []);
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
