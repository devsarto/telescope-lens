<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The last runs of each scheduled task, for its history strip and duration chart. */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('telescope.storage.database.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection() ?: config('database.default'));

        if (! $schema->hasTable('telescope_lens_cron_runs')) {
            $schema->create('telescope_lens_cron_runs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('task_key', 40);
                $table->dateTime('started_at');
                $table->unsignedInteger('duration_ms')->nullable();
                $table->string('status', 20);                    // ok | failed
                $table->string('error', 500)->nullable();

                $table->index(['task_key', 'started_at'], 'tl_cron_runs_task_index');
            });
        }
    }

    public function down(): void
    {
        Schema::connection($this->getConnection() ?: config('database.default'))->dropIfExists('telescope_lens_cron_runs');
    }
};
