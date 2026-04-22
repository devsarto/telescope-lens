<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the telescope_vectors table for pgvector storage.
 *
 * Requires the pgvector extension on your PostgreSQL instance.
 * To enable it: CREATE EXTENSION IF NOT EXISTS vector;
 *
 * Only needed when TELESCOPE_VECTOR_STORE=pgvector.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Enable pgvector extension (idempotent)
        DB::statement('CREATE EXTENSION IF NOT EXISTS vector');

        Schema::create('telescope_vectors', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->string('type', 50)->index();
            $table->text('content');
            $table->string('batch_id', 36)->nullable()->index();
            $table->string('family_hash', 64)->nullable()->index();
            $table->boolean('should_display_on_index')->default(true)->index();
            $table->json('tags')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });

        // Add the vector column (384-dim for all-MiniLM-L6-v2 / nomic-embed-text)
        DB::statement('ALTER TABLE telescope_vectors ADD COLUMN vector vector(384)');

        // IVFFlat index for approximate nearest neighbour search
        DB::statement('CREATE INDEX telescope_vectors_vector_idx ON telescope_vectors USING ivfflat (vector vector_cosine_ops) WITH (lists = 100)');
    }

    public function down(): void
    {
        Schema::dropIfExists('telescope_vectors');
    }
};
