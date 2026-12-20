<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\DB;

/**
 * Adds one observation to an hourly rollup row: the row for the key is created when it is the
 * first of its hour, else its counters are added to and its maxima raised, in one statement
 * each, so concurrent workers and requests never read-modify-write.
 */
class HourlyRollup
{
    use UsesTelescopeDatabase;

    /**
     * @param  array<string, string>  $key  the row's unique key, bucket included
     * @param  array<string, int>     $add  counters to add to
     * @param  array<string, int>     $max  maxima to raise
     * @param  array<string, mixed>   $first  values written only by the hour's first observation
     */
    public function add(string $table, array $key, array $add, array $max = [], array $first = []): void
    {
        if ($this->telescopeQuery($table)->insertOrIgnore($key + $add + $max + $first) === 1) {
            return;
        }

        $grammar = $this->telescopeQuery($table)->getGrammar();
        $col     = fn (string $c) => $grammar->wrap($table . '.' . $c);
        $changes = [];
        foreach ($add as $column => $value) {
            $changes[$column] = DB::raw($col($column) . ' + ' . (int) $value);
        }
        foreach ($max as $column => $value) {
            $value            = (int) $value;
            $changes[$column] = DB::raw('CASE WHEN ' . $col($column) . ' < ' . $value . ' THEN ' . $value . ' ELSE ' . $col($column) . ' END');
        }

        $this->telescopeQuery($table)->where($key)->update($changes);
    }

    /** The histogram bucket (0…15) of a time in ms, by PerformanceRecorder::BUCKETS. */
    public static function bucket(int $ms): int
    {
        foreach (PerformanceRecorder::BUCKETS as $i => $bound) {
            if ($ms <= $bound) {
                return $i;
            }
        }

        return 15;
    }
}
