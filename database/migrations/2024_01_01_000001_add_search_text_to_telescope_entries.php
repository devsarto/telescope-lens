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

        Schema::connection($connection)->table('telescope_entries', function (Blueprint $table) use ($connection) {
            if (! Schema::connection($connection)->hasColumn('telescope_entries', 'search_text')) {
                $table->text('search_text')->nullable()->after('content');
            }
        });
    }

    public function down(): void
    {
        $connection = $this->getConnection() ?: config('database.default');

        Schema::connection($connection)->table('telescope_entries', function (Blueprint $table) use ($connection) {
            if (Schema::connection($connection)->hasColumn('telescope_entries', 'search_text')) {
                $table->dropColumn('search_text');
            }
        });
    }
};
