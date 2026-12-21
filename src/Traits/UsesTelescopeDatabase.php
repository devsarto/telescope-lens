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

    /**
     * A write whose failure the caller swallows. Inside a transaction (Lens's own, or one the
     * application has open around a sync job) it runs in a savepoint: on PostgreSQL a failed
     * statement otherwise leaves the whole transaction aborted, and the caller's next query fails.
     */
    protected function bestEffort(\Closure $write): void
    {
        $connection = DB::connection($this->getTelescopeConnection());

        $connection->transactionLevel() > 0 ? $connection->transaction($write) : $write();
    }
}
