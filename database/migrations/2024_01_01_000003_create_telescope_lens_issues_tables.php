<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Issue tracking tables.
 *
 * These live outside `telescope_entries` on purpose: `telescope:prune` deletes
 * entries after 24 hours by default, while an issue (grouped exception) has to
 * keep its history, status and a snapshot of its latest occurrence for as long
 * as the team cares about it.
 *
 * Every step is guarded so the migration is safe to re-run.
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

        if (! $schema->hasTable('telescope_lens_issues')) {
            $schema->create('telescope_lens_issues', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('fingerprint', 40);
                $table->string('environment', 50)->default('production');
                $table->string('status', 20)->default('unresolved');
                $table->string('exception_class', 255);
                $table->text('message')->nullable();
                $table->string('file', 500)->nullable();
                $table->unsignedInteger('line')->nullable();
                $table->string('culprit', 255)->nullable();
                $table->unsignedBigInteger('occurrences')->default(0);
                $table->unsignedInteger('users_affected')->default(0);
                $table->dateTime('first_seen_at');
                $table->dateTime('last_seen_at');
                $table->string('first_release', 100)->nullable();
                $table->string('last_release', 100)->nullable();
                $table->dateTime('resolved_at')->nullable();
                $table->string('resolved_by', 100)->nullable();
                $table->string('resolved_in_release', 100)->nullable();
                $table->dateTime('regressed_at')->nullable();
                $table->unsignedInteger('regressions')->default(0);
                $table->string('last_entry_uuid', 36)->nullable();
                $table->string('last_batch_id', 36)->nullable();
                $table->longText('sample')->nullable();
                $table->longText('ai_analysis')->nullable();
                $table->dateTime('ai_analysed_at')->nullable();
                $table->dateTime('last_alerted_at')->nullable();
                $table->timestamps();

                $table->unique(['fingerprint', 'environment'], 'tl_issues_fingerprint_env_unique');
                $table->index(['status', 'last_seen_at'], 'tl_issues_status_seen_index');
            });
        }

        if (! $schema->hasTable('telescope_lens_issue_events')) {
            $schema->create('telescope_lens_issue_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('issue_id');
                $table->string('entry_uuid', 36);
                $table->string('batch_id', 36)->nullable();
                $table->string('user_key', 100)->nullable();
                $table->string('release', 100)->nullable();
                $table->string('culprit', 255)->nullable();
                $table->text('message')->nullable();
                $table->dateTime('occurred_at');

                $table->index(['issue_id', 'id'], 'tl_issue_events_issue_index');
                $table->index('entry_uuid', 'tl_issue_events_entry_index');
            });
        }

        if (! $schema->hasTable('telescope_lens_issue_users')) {
            $schema->create('telescope_lens_issue_users', function (Blueprint $table) {
                $table->unsignedBigInteger('issue_id');
                $table->string('user_key', 100);
                $table->dateTime('first_seen_at');

                $table->primary(['issue_id', 'user_key'], 'tl_issue_users_primary');
            });
        }

        if (! $schema->hasTable('telescope_lens_issue_stats')) {
            $schema->create('telescope_lens_issue_stats', function (Blueprint $table) {
                $table->unsignedBigInteger('issue_id');
                $table->dateTime('bucket');
                $table->unsignedInteger('count')->default(0);

                $table->primary(['issue_id', 'bucket'], 'tl_issue_stats_primary');
                $table->index('bucket', 'tl_issue_stats_bucket_index');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection() ?: config('database.default'));

        $schema->dropIfExists('telescope_lens_issue_stats');
        $schema->dropIfExists('telescope_lens_issue_users');
        $schema->dropIfExists('telescope_lens_issue_events');
        $schema->dropIfExists('telescope_lens_issues');
    }
};
