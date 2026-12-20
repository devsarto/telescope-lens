<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Queued jobs per job, queue and hour: how each attempt ended, how long it ran and how long it
 * waited on the queue. Like the per-route table, times are kept as histograms (h0…h15 for the
 * run, w0…w15 for the wait, the buckets of PerformanceRecorder::BUCKETS), so one UPDATE per
 * attempt records them and percentiles are read back without storing every attempt.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('telescope.storage.database.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection() ?: config('database.default'));

        if (! $schema->hasTable('telescope_lens_jobs')) {
            $schema->create('telescope_lens_jobs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('app', 100)->default('');
                $table->string('environment', 50);
                $table->string('name', 255);
                $table->string('queue', 100);
                $table->string('connection', 50);
                $table->dateTime('bucket');
                $table->unsignedInteger('attempts')->default(0);
                $table->unsignedInteger('processed')->default(0);
                $table->unsignedInteger('failed')->default(0);
                $table->unsignedInteger('released')->default(0);
                $table->unsignedInteger('timed_out')->default(0);
                $table->unsignedBigInteger('total_ms')->default(0);
                $table->unsignedInteger('max_ms')->default(0);
                $table->unsignedInteger('waits')->default(0);
                $table->unsignedBigInteger('total_wait_ms')->default(0);
                $table->unsignedInteger('max_wait_ms')->default(0);
                for ($i = 0; $i < 16; $i++) {
                    $table->unsignedInteger('h' . $i)->default(0);
                }
                for ($i = 0; $i < 16; $i++) {
                    $table->unsignedInteger('w' . $i)->default(0);
                }

                $table->unique(['app', 'environment', 'name', 'queue', 'connection', 'bucket'], 'tl_jobs_unique');
                $table->index('bucket', 'tl_jobs_bucket_index');
            });
        }
    }

    public function down(): void
    {
        Schema::connection($this->getConnection() ?: config('database.default'))->dropIfExists('telescope_lens_jobs');
    }
};
