<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('telescope.storage.database.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection() ?: config('database.default'));
        if (! $schema->hasTable('telescope_lens_ticket_deliveries')) {
            $schema->create('telescope_lens_ticket_deliveries', function (Blueprint $table) {
                $table->bigIncrements('id');
                // No foreign key, like the other issue tables: IssueRepository::delete() removes these rows.
                $table->unsignedBigInteger('issue_id');
                $table->string('target', 12);
                $table->string('operation', 48);
                $table->dateTime('started_at');
                $table->string('result', 500)->nullable();
                $table->unique(['issue_id', 'target', 'operation'], 'tl_ticket_delivery_unique');
            });
        }

        if (! $schema->hasColumn('telescope_lens_cron', 'last_skipped_at')) {
            $schema->table('telescope_lens_cron', function (Blueprint $table) {
                $table->dateTime('last_skipped_at')->nullable();
                $table->unsignedInteger('background_runs')->default(0);
                $table->boolean('background_overlap')->default(false);
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection() ?: config('database.default'));
        $schema->dropIfExists('telescope_lens_ticket_deliveries');
        if ($schema->hasColumn('telescope_lens_cron', 'last_skipped_at')) {
            $schema->table('telescope_lens_cron', function (Blueprint $table) {
                $table->dropColumn(['last_skipped_at', 'background_runs', 'background_overlap']);
            });
        }
    }
};
