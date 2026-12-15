<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Performance per route per hour, and the state of every scheduled task.
 *
 * Response times are kept as a histogram (fixed buckets h0…h15) rather than a list,
 * so one UPDATE per request records them and p50 / p95 / p99 can be read back
 * without storing every request.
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

        if (! $schema->hasTable('telescope_lens_perf')) {
            $schema->create('telescope_lens_perf', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('app', 100)->default('');
                $table->string('environment', 50);
                $table->string('method', 10);
                $table->string('route', 255);
                $table->dateTime('bucket');
                $table->unsignedInteger('count')->default(0);
                $table->unsignedInteger('errors')->default(0);
                $table->unsignedBigInteger('total_ms')->default(0);
                $table->unsignedInteger('max_ms')->default(0);
                $table->unsignedBigInteger('queries')->default(0);
                for ($i = 0; $i < 16; $i++) {
                    $table->unsignedInteger('h' . $i)->default(0);
                }

                $table->unique(['app', 'environment', 'method', 'route', 'bucket'], 'tl_perf_unique');
                $table->index('bucket', 'tl_perf_bucket_index');
            });
        }

        if (! $schema->hasTable('telescope_lens_cron')) {
            $schema->create('telescope_lens_cron', function (Blueprint $table) {
                $table->string('task_key', 40)->primary();
                $table->string('label', 255);
                $table->string('expression', 100);
                $table->string('timezone', 64)->nullable();
                $table->dateTime('last_started_at')->nullable();
                $table->dateTime('last_finished_at')->nullable();
                $table->unsignedInteger('last_duration_ms')->nullable();
                $table->string('last_status', 20)->nullable();     // ok | failed | skipped | running
                $table->integer('last_exit_code')->nullable();
                $table->string('last_error', 500)->nullable();
                $table->unsignedBigInteger('runs')->default(0);
                $table->unsignedInteger('failures_in_row')->default(0);
                $table->string('state', 20)->default('ok');        // ok | failing | missed
                $table->dateTime('state_changed_at')->nullable();
                $table->dateTime('seen_in_schedule_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection() ?: config('database.default'));
        $schema->dropIfExists('telescope_lens_cron');
        $schema->dropIfExists('telescope_lens_perf');
    }
};
