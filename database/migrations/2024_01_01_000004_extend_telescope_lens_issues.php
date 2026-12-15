<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Richer events, workflow and outside monitoring.
 *
 *   issues        + app, type, level, handled, assignee, snooze conditions,
 *                   "resolve in next release", external link
 *   issue events  + event id, tags, level, handled
 *   new tables    issue tags (distribution), issue activity (comments + history),
 *                 seen event ids (retry safety), merged fingerprints, releases,
 *                 apps (heartbeats of the applications that report here)
 *
 * Additive, and every step is guarded so it is safe to re-run.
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

        if ($schema->hasTable('telescope_lens_issues')) {
            $add = function (string $column, \Closure $definition) use ($schema) {
                if (! $schema->hasColumn('telescope_lens_issues', $column)) {
                    $schema->table('telescope_lens_issues', $definition);
                }
            };

            // '' = this application; a name = an application reporting to this monitor.
            $add('app', fn (Blueprint $t) => $t->string('app', 100)->default(''));
            $add('type', fn (Blueprint $t) => $t->string('type', 20)->default('exception'));
            $add('level', fn (Blueprint $t) => $t->string('level', 20)->default('error'));
            $add('handled', fn (Blueprint $t) => $t->boolean('handled')->nullable());
            $add('assignee', fn (Blueprint $t) => $t->string('assignee', 150)->nullable());
            $add('snooze_until', fn (Blueprint $t) => $t->dateTime('snooze_until')->nullable());
            $add('snooze_until_count', fn (Blueprint $t) => $t->unsignedBigInteger('snooze_until_count')->nullable());
            $add('snooze_until_users', fn (Blueprint $t) => $t->unsignedInteger('snooze_until_users')->nullable());
            $add('resolve_in_next_release', fn (Blueprint $t) => $t->boolean('resolve_in_next_release')->default(false));
            $add('external_url', fn (Blueprint $t) => $t->string('external_url', 500)->nullable());
        }

        if ($schema->hasTable('telescope_lens_issue_events')) {
            $add = function (string $column, \Closure $definition) use ($schema) {
                if (! $schema->hasColumn('telescope_lens_issue_events', $column)) {
                    $schema->table('telescope_lens_issue_events', $definition);
                }
            };

            // Events that did not come from a Telescope entry keep entry_uuid = '' and carry their own id.
            $add('event_id', fn (Blueprint $t) => $t->string('event_id', 64)->nullable());
            $add('tags', fn (Blueprint $t) => $t->text('tags')->nullable());
            $add('level', fn (Blueprint $t) => $t->string('level', 20)->nullable());
            $add('handled', fn (Blueprint $t) => $t->boolean('handled')->nullable());
        }

        if (! $schema->hasTable('telescope_lens_issue_tags')) {
            $schema->create('telescope_lens_issue_tags', function (Blueprint $table) {
                $table->unsignedBigInteger('issue_id');
                $table->string('tag_key', 50);
                $table->string('tag_value', 150);
                $table->unsignedBigInteger('times')->default(0);

                $table->primary(['issue_id', 'tag_key', 'tag_value'], 'tl_issue_tags_primary');
                $table->index(['tag_key', 'tag_value'], 'tl_issue_tags_lookup_index');
            });
        }

        // Ids of events that arrived by a route that can deliver twice (the spool, an agent's
        // retry). Occurrence rows are trimmed and a storm writes none, so they cannot say.
        if (! $schema->hasTable('telescope_lens_seen_events')) {
            $schema->create('telescope_lens_seen_events', function (Blueprint $table) {
                $table->string('event_id', 64);
                $table->dateTime('seen_at');

                $table->primary('event_id', 'tl_seen_events_primary');
                $table->index('seen_at', 'tl_seen_events_seen_index');
            });
        }

        // Fingerprints that were merged into another issue: their events are counted there.
        if (! $schema->hasTable('telescope_lens_merged_fingerprints')) {
            $schema->create('telescope_lens_merged_fingerprints', function (Blueprint $table) {
                $table->string('fingerprint', 40);
                $table->string('environment', 50);
                $table->unsignedBigInteger('issue_id');
                $table->string('title', 255)->nullable();   // what the merged issue was, for unmerging
                $table->dateTime('merged_at');

                $table->primary(['fingerprint', 'environment'], 'tl_merged_fingerprints_primary');
                $table->index('issue_id', 'tl_merged_fingerprints_issue_index');
            });
        }

        if (! $schema->hasTable('telescope_lens_issue_activity')) {
            $schema->create('telescope_lens_issue_activity', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('issue_id');
                $table->string('actor', 150)->nullable();   // null = the system
                $table->string('action', 40);               // comment, resolved, assigned, regressed, …
                $table->text('body')->nullable();           // comment text
                $table->text('data')->nullable();           // JSON details of the change
                $table->dateTime('created_at');

                $table->index(['issue_id', 'id'], 'tl_issue_activity_issue_index');
            });
        }

        if (! $schema->hasTable('telescope_lens_releases')) {
            $schema->create('telescope_lens_releases', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('app', 100)->default('');
                $table->string('environment', 50);
                $table->string('version', 100);
                $table->dateTime('first_seen_at');
                $table->dateTime('last_seen_at');
                $table->dateTime('deployed_at')->nullable();   // set by `telescope-lens:release`

                $table->unique(['app', 'environment', 'version'], 'tl_releases_unique');
            });
        }

        if (! $schema->hasTable('telescope_lens_apps')) {
            $schema->create('telescope_lens_apps', function (Blueprint $table) {
                $table->string('app', 100);
                $table->string('environment', 50);
                $table->dateTime('first_seen_at');
                $table->dateTime('last_heartbeat_at')->nullable();
                $table->dateTime('last_event_at')->nullable();
                $table->string('release', 100)->nullable();
                $table->string('url', 500)->nullable();            // the application's own base URL
                $table->dateTime('last_check_at')->nullable();     // uptime check of health_url
                $table->boolean('last_check_ok')->nullable();
                $table->unsignedInteger('last_check_ms')->nullable();
                $table->string('last_check_error', 255)->nullable();
                $table->string('state', 20)->default('up');        // up | silent | down
                $table->dateTime('state_changed_at')->nullable();

                $table->primary(['app', 'environment'], 'tl_apps_primary');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection() ?: config('database.default'));

        $schema->dropIfExists('telescope_lens_apps');
        $schema->dropIfExists('telescope_lens_merged_fingerprints');
        $schema->dropIfExists('telescope_lens_seen_events');
        $schema->dropIfExists('telescope_lens_releases');
        $schema->dropIfExists('telescope_lens_issue_activity');
        $schema->dropIfExists('telescope_lens_issue_tags');

        foreach ([
            'telescope_lens_issue_events' => ['event_id', 'tags', 'level', 'handled'],
            'telescope_lens_issues'       => [
                'app', 'type', 'level', 'handled', 'assignee', 'snooze_until', 'snooze_until_count',
                'snooze_until_users', 'resolve_in_next_release', 'external_url',
            ],
        ] as $table => $columns) {
            if (! $schema->hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if ($schema->hasColumn($table, $column)) {
                    $schema->table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }
};
