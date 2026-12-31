<?php

use DevSarto\TelescopeLens\Services\VectorTable;
use Illuminate\Database\Migrations\Migration;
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
 *   • when the connection is Postgres AND vector_store=pgvector, a `vector`
 *     column (sized for the configured embedding model) + HNSW index are
 *     added so the table doubles as the vector store. When pgvector is chosen
 *     later, `telescope-lens:configure` or `telescope-lens:sync-entries` adds
 *     them. Qdrant installs use this table only as a checkpoint store.
 *
 * Idempotent, so it is safe to re-run after partial failures. See VectorTable.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = new VectorTable();

        if (config('telescope-lens.vector_store.driver', 'qdrant') === 'pgvector'
            && DB::connection(VectorTable::connectionName())->getDriverName() === 'pgsql') {
            $table->ensureVectorColumn();
        } else {
            $table->ensure();
        }
    }

    public function down(): void
    {
        Schema::connection(VectorTable::connectionName())->dropIfExists(VectorTable::NAME);
    }
};
