<?php

namespace DevSarto\TelescopeLens\Services;

use Illuminate\Support\Facades\DB;
use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Dtos\VectorPoint;

/**
 * pgvector-backed vector store.
 *
 * Requires the pgvector extension on your PostgreSQL instance and the
 * `telescope_vectors` table created by the telescope-lens pgvector migration.
 *
 * Enable by setting TELESCOPE_VECTOR_STORE=pgvector in your .env.
 */
class PgvectorService implements VectorStore
{
    protected string $table;

    public function __construct(protected ?string $connection = null, string $table = 'telescope_vectors')
    {
        $this->connection = $connection ?? config('telescope-lens.pgvector.connection', config('database.default', 'pgsql'));
        $this->table      = $table;
    }

    /**
     * Multi-row upsert for efficiency. created_at is intentionally excluded from the
     * update column list so the original insertion timestamp is preserved on re-index.
     *
     * @param VectorPoint[] $points
     */
    public function upsertBatch(array $points): bool
    {
        if (empty($points)) {
            return true;
        }

        $rows = [];
        foreach ($points as $point) {
            $payload = $point->payload;
            $rows[]  = [
                'uuid'                    => $point->uuid,
                'vector'                  => '[' . implode(',', $point->vector) . ']',
                'type'                    => $payload['type'],
                'content'                 => $payload['content'] ?? $payload['search_text'] ?? '',
                'content_hash'            => $payload['content_hash'] ?? null,
                'created_at'              => $payload['created_at'],
                'embedded_at'             => $payload['embedded_at'] ?? now()->toDateTimeString(),
                'batch_id'                => $payload['batch_id'] ?? null,
                'family_hash'             => $payload['family_hash'] ?? null,
                'should_display_on_index' => (int) ($payload['should_display_on_index'] ?? 1),
                'tags'                    => json_encode($payload['tags'] ?? []),
            ];
        }

        DB::connection($this->connection)->table($this->table)->upsert(
            $rows,
            ['uuid'],
            ['vector', 'type', 'content', 'content_hash', 'embedded_at', 'batch_id', 'family_hash', 'should_display_on_index', 'tags']
        );

        return true;
    }

    /** ANN search; returns matched UUIDs ranked by cosine distance. */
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
            if (is_int($key)) {
                $query->where('type', '!=', $value);
            } else {
                $query->where($key, '!=', $value);
            }
        }

        return $query->pluck('uuid')->toArray();
    }

    /**
     * Search only entries marked as displayable on the index.
     */
    public function searchIndexableEntries(array $vector, array $filters = [], array $exclude = [], int $limit = 20): array
    {
        $filters['should_display_on_index'] = 1;

        return $this->search($vector, $filters, $exclude, $limit);
    }

    /** Delete all but the $keep most-recent entries (by created_at). Returns deleted count. */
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

    /** Delete all entries created before $before (ISO-8601). Returns deleted count. */
    public function pruneBefore(string $before): int
    {
        return DB::connection($this->connection)
            ->table($this->table)
            ->where('created_at', '<', $before)
            ->delete();
    }

    /**
     * Truncate the telescope_vectors table.
     * Use when switching embedding models — clears stale vectors so --fresh re-indexes everything.
     * A dimension change on pgvector also requires a manual migration to alter the column type.
     */
    public function reset(): bool
    {
        DB::connection($this->connection)->table($this->table)->truncate();
        return true;
    }
}
