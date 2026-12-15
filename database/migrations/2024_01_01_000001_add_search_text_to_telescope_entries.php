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
        $connection = $this->getConnection() ?: config('database.default');

        // Telescope publishes its own migration stamped with the day it was installed, so
        // on a fresh database (or `migrate:fresh`) this one usually runs first, before
        // `telescope_entries` exists. In that case there is nothing to alter yet: the
        // service provider adds the column as soon as the migration run has finished
        // (see TelescopeLensServiceProvider::ensureSearchTextColumn).
        if (! Schema::connection($connection)->hasTable('telescope_entries')) {
            return;
        }

        if (! Schema::connection($connection)->hasColumn('telescope_entries', 'search_text')) {
            Schema::connection($connection)->table('telescope_entries', function (Blueprint $table) {
                $table->text('search_text')->nullable();
            });
        }
    }

    public function down(): void
    {
        $connection = $this->getConnection() ?: config('database.default');

        if (Schema::connection($connection)->hasTable('telescope_entries')
            && Schema::connection($connection)->hasColumn('telescope_entries', 'search_text')) {
            Schema::connection($connection)->table('telescope_entries', function (Blueprint $table) {
                $table->dropColumn('search_text');
            });
        }
    }
};
