<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When each alert rule last fired for each issue. Lets every rule keep its own
 * cooldown ("page on-call once per issue, post to Slack at most every 30 min").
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

        if (! $schema->hasTable('telescope_lens_alert_log')) {
            $schema->create('telescope_lens_alert_log', function (Blueprint $table) {
                $table->unsignedBigInteger('issue_id');
                $table->string('rule', 50);
                $table->dateTime('last_sent_at');

                $table->primary(['issue_id', 'rule'], 'tl_alert_log_primary');
            });
        }
    }

    public function down(): void
    {
        Schema::connection($this->getConnection() ?: config('database.default'))->dropIfExists('telescope_lens_alert_log');
    }
};
