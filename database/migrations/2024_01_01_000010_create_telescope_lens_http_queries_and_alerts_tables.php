<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Three tables for the HTTP, Queries and Alerts pages:
 *
 *   • telescope_lens_http: outgoing HTTP calls per host and hour (count, failures, a time
 *     histogram), as for routes and jobs;
 *   • telescope_lens_queries: query patterns per hour (executions, time histogram, N+1 hits);
 *   • telescope_lens_alerts_sent: one row per alert or notice sent to a channel, and whether
 *     it got there.
 *
 * And one column on telescope_lens_issues, `regressed_in_release`: the release an issue came
 * back in, which the Releases page lists it under (`last_release` moves on with every event).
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

        if (! $schema->hasTable('telescope_lens_http')) {
            $schema->create('telescope_lens_http', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('app', 100)->default('');
                $table->string('environment', 50);
                $table->string('host', 255);
                $table->dateTime('bucket');
                $table->unsignedInteger('calls')->default(0);
                $table->unsignedInteger('responses')->default(0);
                $table->unsignedInteger('server_errors')->default(0);
                $table->unsignedInteger('client_errors')->default(0);
                $table->unsignedInteger('connection_errors')->default(0);
                $table->unsignedBigInteger('total_ms')->default(0);
                $table->unsignedInteger('max_ms')->default(0);
                for ($i = 0; $i < 16; $i++) {
                    $table->unsignedInteger('h' . $i)->default(0);
                }
                $table->unique(['app', 'environment', 'host', 'bucket'], 'tl_http_unique');
                $table->index('bucket', 'tl_http_bucket_index');
            });
        }

        if (! $schema->hasTable('telescope_lens_queries')) {
            $schema->create('telescope_lens_queries', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('app', 100)->default('');
                $table->string('environment', 50);
                $table->string('hash', 40);
                $table->string('connection', 50);
                $table->text('sql');
                $table->string('location', 255)->nullable();
                // Telescope's family hash (md5 of the SQL) of one statement of the pattern: its
                // query entries are found by an indexed column.
                $table->string('family_hash', 32)->nullable();
                $table->dateTime('bucket');
                $table->unsignedInteger('executions')->default(0);
                $table->unsignedInteger('runs')->default(0);
                $table->unsignedInteger('n_plus_one')->default(0);
                // Microseconds: most queries take under a millisecond.
                $table->unsignedBigInteger('total_us')->default(0);
                $table->unsignedInteger('max_ms')->default(0);
                for ($i = 0; $i < 16; $i++) {
                    $table->unsignedInteger('h' . $i)->default(0);
                }
                $table->unique(['app', 'environment', 'hash', 'bucket'], 'tl_queries_unique');
                $table->index('bucket', 'tl_queries_bucket_index');
            });
        }

        if (! $schema->hasTable('telescope_lens_alerts_sent')) {
            $schema->create('telescope_lens_alerts_sent', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('issue_id')->nullable();
                $table->string('reason', 50);
                $table->string('headline', 255);
                $table->string('channel', 100);
                $table->string('channel_type', 20);
                $table->boolean('delivered');
                $table->string('error', 500)->nullable();
                $table->dateTime('sent_at');
                $table->index('sent_at', 'tl_alerts_sent_at_index');
                $table->index('issue_id', 'tl_alerts_sent_issue_index');
            });
        }

        if ($schema->hasTable('telescope_lens_issues') && ! $schema->hasColumn('telescope_lens_issues', 'regressed_in_release')) {
            $schema->table('telescope_lens_issues', fn (Blueprint $table) => $table->string('regressed_in_release', 100)->nullable());
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection() ?: config('database.default'));
        foreach (['telescope_lens_http', 'telescope_lens_queries', 'telescope_lens_alerts_sent'] as $table) {
            $schema->dropIfExists($table);
        }
        if ($schema->hasTable('telescope_lens_issues') && $schema->hasColumn('telescope_lens_issues', 'regressed_in_release')) {
            $schema->table('telescope_lens_issues', fn (Blueprint $table) => $table->dropColumn('regressed_in_release'));
        }
    }
};
