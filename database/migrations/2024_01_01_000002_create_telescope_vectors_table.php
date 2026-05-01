<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `telescope_vectors` table on every supported driver.
 *
 *   • metadata-only columns are created on any driver — they back two
 *     runtime paths used regardless of vector store choice:
 *         - IndexBatchJob       reads `content_hash` for idempotency
 *         - SyncEntriesCommand  reads `embedded_at` for resume-safe backfill
 *
 *   • when the telescope connection is Postgres AND vector_store=pgvector,
 *     a `vector(384)` column + HNSW index are added so the table doubles
 *     as the vector store. Qdrant installs use this table only as a
 *     checkpoint store (vectors live in Qdrant).
 *
 * Idempotent: every step is guarded by hasTable / hasColumn / index lookup,
 * so it is safe to re-run after partial failures.
 */
return new class extends Migration
{
    public function up(): void
    {
        $connectionName = config('telescope-sarto.pgvector.connection')
            ?: config('telescope.storage.database.connection');

        $connection = DB::connection($connectionName);
        $schema     = Schema::connection($connectionName);
        $driver     = $connection->getDriverName();
        $store      = config('telescope-sarto.vector_store.driver', 'qdrant');

        // ── 1. Base metadata table — every driver ────────────────────────────
        if (! $schema->hasTable('telescope_vectors')) {
            $schema->create('telescope_vectors', function (Blueprint $table) {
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
        } else {
            // Backfill checkpoint columns on older schemas.
            $schema->table('telescope_vectors', function (Blueprint $table) use ($schema) {
                if (! $schema->hasColumn('telescope_vectors', 'content_hash')) {
                    $table->string('content_hash', 32)->nullable();
                }
                if (! $schema->hasColumn('telescope_vectors', 'embedded_at')) {
                    $table->timestamp('embedded_at')->nullable();
                }
            });
        }

        // ── 2. pgvector-only: enable extension + add vector column + HNSW ────
        if ($store !== 'pgvector' || $driver !== 'pgsql') {
            return;
        }

        try {
            $connection->statement('CREATE EXTENSION IF NOT EXISTS vector');
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                "telescope-sarto: failed to enable the pgvector PostgreSQL extension.\n"
                . "Underlying error: {$e->getMessage()}\n\n"
                . "Fix one of the following and re-run `php artisan migrate`:\n"
                . "  1. Install pgvector on your Postgres server:\n"
                . "       Debian/Ubuntu : sudo apt install postgresql-<VER>-pgvector\n"
                . "       Docker        : pgvector/pgvector:pg16  (or pg15/pg17)\n"
                . "       macOS (brew)  : brew install pgvector\n"
                . "  2. Or switch to Qdrant (no DB extension needed):\n"
                . "       echo 'TELESCOPE_VECTOR_STORE=qdrant' >> .env\n"
                . "  3. Or run the CREATE EXTENSION as a Postgres superuser once,\n"
                . "     then re-run this migration as your app user.",
                previous: $e
            );
        }

        if (! $schema->hasColumn('telescope_vectors', 'vector')) {
            $connection->statement('ALTER TABLE telescope_vectors ADD COLUMN vector vector(384)');
        }

        $hasHnsw = $connection->selectOne(
            "SELECT 1 FROM pg_indexes WHERE tablename = 'telescope_vectors' AND indexname = 'telescope_vectors_vector_hnsw_idx'"
        );
        if (! $hasHnsw) {
            // Drop the legacy IVFFlat index (v1.x) if present.
            $connection->statement('DROP INDEX IF EXISTS telescope_vectors_vector_idx');
            $connection->statement(
                'CREATE INDEX telescope_vectors_vector_hnsw_idx ON telescope_vectors '
                . 'USING hnsw (vector vector_cosine_ops) WITH (m = 16, ef_construction = 64)'
            );
        }
    }

    public function down(): void
    {
        $connectionName = config('telescope-sarto.pgvector.connection')
            ?: config('telescope.storage.database.connection');

        Schema::connection($connectionName)->dropIfExists('telescope_vectors');
    }
};
