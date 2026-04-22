<?php

namespace DevSarto\TelescopeSarto\Services;

use Illuminate\Support\Facades\DB;
use DevSarto\TelescopeSarto\Contracts\VectorStore;

/**
 * pgvector-backed vector store.
 *
 * Requires the pgvector extension on your PostgreSQL instance and the
 * `telescope_vectors` table created by the telescope-sarto pgvector migration.
 *
 * Enable by setting TELESCOPE_VECTOR_STORE=pgvector in your .env.
 */
class PgvectorService implements VectorStore
{
    protected string $connection;
    protected string $table;

    public function __construct(?string $connection = null, string $table = 'telescope_vectors')
    {
        $this->connection = $connection ?? config('telescope-sarto.pgvector.connection', config('database.default', 'pgsql'));
        $this->table      = $table;
    }

    public function upsertBatch(array $points): bool
    {
        foreach ($points as $point) {
            $vector  = $point['vector'];
            $payload = $point['payload'];

            DB::connection($this->connection)->table($this->table)->upsert(
                [[
                    'uuid'                    => $point['uuid'],
                    'vector'                  => '[' . implode(',', $vector) . ']',
                    'type'                    => $payload['type'],
                    'content'                 => $payload['content'] ?? $payload['search_text'] ?? '',
                    'created_at'              => $payload['created_at'],
                    'batch_id'                => $payload['batch_id'] ?? null,
                    'family_hash'             => $payload['family_hash'] ?? null,
                    'should_display_on_index' => (int) ($payload['should_display_on_index'] ?? 1),
                    'tags'                    => json_encode($payload['tags'] ?? []),
                ]],
                ['uuid'],
                ['vector', 'type', 'content', 'created_at', 'batch_id', 'family_hash', 'should_display_on_index', 'tags']
            );
        }
        return true;
    }

    public function search(array $vector, array $filters = [], array $exclude = [], int $limit = 20): array
    {
        $vectorStr = '[' . implode(',', $vector) . ']';

        $query = DB::connection($this->connection)
            ->table($this->table)
            ->selectRaw('uuid, (vector <=> ?) AS distance', [$vectorStr])
            ->orderByRaw('vector <=> ?', [$vectorStr])
            ->limit($limit);

        foreach ($filters as $key => $value) {
            $query->where($key, $value);
        }
        foreach ($exclude as $key => $value) {
            $query->where($key, '!=', $value);
        }

        return $query->pluck('uuid')->toArray();
    }

    public function searchByBatchId(string $batchId, int $limit = 100): array
    {
        return DB::connection($this->connection)
            ->table($this->table)
            ->where('batch_id', $batchId)
            ->limit($limit)
            ->pluck('uuid')
            ->toArray();
    }

    public function searchByFamilyHash(string $familyHash, int $limit = 100): array
    {
        return DB::connection($this->connection)
            ->table($this->table)
            ->where('family_hash', $familyHash)
            ->limit($limit)
            ->pluck('uuid')
            ->toArray();
    }

    public function pruneKeepRecent(int $keep): int
    {
        $subQuery = DB::connection($this->connection)
            ->table($this->table)
            ->orderByDesc('created_at')
            ->limit($keep)
            ->pluck('uuid');

        return DB::connection($this->connection)
            ->table($this->table)
            ->whereNotIn('uuid', $subQuery)
            ->delete();
    }

    public function pruneBefore(string $before): int
    {
        return DB::connection($this->connection)
            ->table($this->table)
            ->where('created_at', '<', $before)
            ->delete();
    }
}
