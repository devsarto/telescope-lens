<?php

namespace DevSarto\TelescopeSarto\Traits;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

trait UsesTelescopeDatabase
{
    protected function getTelescopeConnection(): string
    {
        $configured = config('telescope.storage.database.connection');

        return $configured ?: config('database.default');
    }

    protected function telescopeQuery(): Builder
    {
        return DB::connection($this->getTelescopeConnection())
            ->table('telescope_entries');
    }
}
