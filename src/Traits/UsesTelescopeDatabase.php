<?php

namespace DevSarto\TelescopeLens\Traits;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Provides telescopeQuery() for DB access on the correct Telescope connection. */
trait UsesTelescopeDatabase
{
    /** Resolves the configured Telescope database connection name. */
    protected function getTelescopeConnection(): string
    {
        $configured = config('telescope.storage.database.connection');

        return $configured ?: config('database.default');
    }

    /** Returns a query builder scoped to the Telescope connection and the given table. */
    protected function telescopeQuery(string $table = 'telescope_entries'): Builder
    {
        return DB::connection($this->getTelescopeConnection())
            ->table($table);
    }
}
