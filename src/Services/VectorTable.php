<?php

namespace DevSarto\TelescopeLens\Services;

use DevSarto\TelescopeLens\Support\EmbeddingModels;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The `telescope_vectors` table: which batches were embedded and with what text, on every
 * driver; and, with the pgvector store, the vectors themselves.
 */
class VectorTable
{
    public const NAME = 'telescope_vectors';

    private const HNSW_INDEX = 'telescope_vectors_vector_hnsw_idx';

    /** pgvector cannot put an HNSW index on longer vectors: searching those reads every row. */
    private const MAX_INDEXED_DIMENSIONS = 2000;

    private readonly ?string $connection;

    public function __construct(?string $connection = null)
    {
        $this->connection = $connection ?? self::connectionName();
    }

    /** The connection that holds it: TELESCOPE_PGVECTOR_CONNECTION, else Telescope's own. */
    public static function connectionName(): ?string
    {
        return config('telescope-lens.pgvector.connection') ?: config('telescope.storage.database.connection');
    }

    /** Creates the table, or adds the columns an older version's table lacks. */
    public function ensure(): void
    {
        if (! $this->schema()->hasTable(self::NAME)) {
            $this->schema()->create(self::NAME, function (Blueprint $table) {
                $table->string('uuid', 36)->primary();
                $table->string('type', 50)->index();
                $table->text('content')->nullable();
                $table->string('content_hash', 32)->nullable()
                      ->comment('md5 of search_text — IndexBatchJob idempotency');
                $table->string('batch_id', 36)->nullable();
                $table->string('family_hash', 64)->nullable();
                $table->boolean('should_display_on_index')->default(true);
                $table->json('tags')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('embedded_at')->nullable()
                      ->comment('Set when the vector was last written — SyncEntriesCommand resume checkpoint');

                $table->index('batch_id');
                $table->index('created_at');
            });

            return;
        }

        $missing = fn (string $column) => ! $this->schema()->hasColumn(self::NAME, $column);
        $hash    = $missing('content_hash');
        $at      = $missing('embedded_at');

        if ($hash || $at) {
            $this->schema()->table(self::NAME, function (Blueprint $table) use ($hash, $at) {
                $hash && $table->string('content_hash', 32)->nullable();
                $at && $table->timestamp('embedded_at')->nullable();
            });
        }
    }

    /**
     * Adds the pgvector column, sized for the configured embedding model.
     *
     * @throws \RuntimeException
     */
    public function ensureVectorColumn(): void
    {
        $this->requirePostgres();
        $this->ensure();
        $this->enableExtension();

        $stored     = $this->dimensions();
        $dimensions = EmbeddingModels::dimensions();

        if ($stored !== null && $stored !== $dimensions) {
            throw EmbeddingModels::mismatch($stored);
        }
        if ($stored === null) {
            $this->db()->statement("ALTER TABLE {$this->table()} ADD COLUMN vector vector({$dimensions})");
        }
        if ($dimensions > self::MAX_INDEXED_DIMENSIONS) {
            return;
        }

        // The legacy IVFFlat index (v1.x), if present.
        $this->db()->statement('DROP INDEX IF EXISTS telescope_vectors_vector_idx');
        $this->db()->statement('CREATE INDEX IF NOT EXISTS ' . self::HNSW_INDEX . " ON {$this->table()} "
            . 'USING hnsw (vector vector_cosine_ops) WITH (m = 16, ef_construction = 64)');
    }

    /** Deletes every vector and makes the column again, for the configured embedding model. */
    public function recreateVectorColumn(): void
    {
        $this->requirePostgres();
        $this->ensure();
        $this->db()->table(self::NAME)->truncate();

        if ($this->schema()->hasColumn(self::NAME, 'vector')) {
            $this->db()->statement("ALTER TABLE {$this->table()} DROP COLUMN vector");
        }

        $this->ensureVectorColumn();
    }

    /** The length of the vectors the column takes, or null when there is no such column. */
    private function dimensions(): ?int
    {
        $row = $this->db()->selectOne(
            "SELECT atttypmod AS dimensions FROM pg_attribute WHERE attrelid = '{$this->table()}'::regclass AND attname = 'vector' AND NOT attisdropped"
        );

        return $row === null ? null : (int) $row->dimensions;
    }

    private function requirePostgres(): void
    {
        if ($this->db()->getDriverName() !== 'pgsql') {
            throw new \RuntimeException(sprintf(
                'The pgvector store needs PostgreSQL, but the "%s" connection is %s. Set TELESCOPE_PGVECTOR_CONNECTION '
                . 'to a PostgreSQL connection, or use Qdrant (TELESCOPE_VECTOR_STORE=qdrant).',
                $this->db()->getName(),
                $this->db()->getDriverName(),
            ));
        }
    }

    private function enableExtension(): void
    {
        try {
            $this->db()->statement('CREATE EXTENSION IF NOT EXISTS vector');
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                "telescope-lens: failed to enable the pgvector PostgreSQL extension.\n"
                . "Underlying error: {$e->getMessage()}\n\n"
                . "Fix one of the following and run the command again:\n"
                . "  1. Install pgvector on your Postgres server:\n"
                . "       Debian/Ubuntu : sudo apt install postgresql-<VER>-pgvector\n"
                . "       Docker        : pgvector/pgvector:pg16  (or pg15/pg17)\n"
                . "       macOS (brew)  : brew install pgvector\n"
                . "  2. Or switch to Qdrant (no DB extension needed): TELESCOPE_VECTOR_STORE=qdrant in .env\n"
                . "  3. Or run CREATE EXTENSION vector once as a Postgres superuser.",
                previous: $e
            );
        }
    }

    /** For raw statements, which Laravel gives no table prefix. */
    private function table(): string
    {
        return $this->db()->getTablePrefix() . self::NAME;
    }

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private function schema(): Builder
    {
        return $this->db()->getSchemaBuilder();
    }
}
