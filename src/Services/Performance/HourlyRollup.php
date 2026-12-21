<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Telescope\Telescope;

/**
 * Adds one observation to an hourly rollup row: its counters are added to and its maxima
 * raised in one UPDATE, and the row is created when the observation is the first of its hour.
 * Each is one statement, so concurrent workers and requests never read-modify-write.
 *
 * The writes are Lens's own bookkeeping, not the application's work:
 *
 *   • Telescope does not record them, so they are not entries of the request or job they count;
 *   • inside a transaction the application has open (a sync job's attempt ends there) they run
 *     in a savepoint, so a failed write (a table not migrated yet) cannot abort it.
 */
class HourlyRollup
{
    use UsesTelescopeDatabase;

    /**
     * @param  array<string, string>  $key  the row's unique key, bucket included
     * @param  array<string, int>     $add  counters to add to
     * @param  array<string, int>     $max  maxima to raise
     * @param  array<string, mixed>   $first  values written only by the hour's first observation
     * @param  int|null  $maxRowsPerHour  past this many rows in the hour, a new key is not recorded
     */
    public function add(string $table, array $key, array $add, array $max = [], array $first = [], ?int $maxRowsPerHour = null): void
    {
        Telescope::withoutRecording(fn () => $this->bestEffort(
            fn () => $this->write($table, $key, $add, $max, $first, $maxRowsPerHour)
        ));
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

    private function write(string $table, array $key, array $add, array $max, array $first, ?int $maxRowsPerHour): void
    {
        // The row is there for every observation of the hour but its first: one statement.
        if ($this->raise($table, $key, $add, $max) > 0) {
            return;
        }
        if ($maxRowsPerHour !== null && $this->telescopeQuery($table)->where('bucket', $key['bucket'])->count() >= $maxRowsPerHour) {
            return;
        }
        if ($this->telescopeQuery($table)->insertOrIgnore($key + $add + $max + $first) === 1) {
            return;
        }

        // Another process created the row between the two statements.
        $this->raise($table, $key, $add, $max);
    }

    /** @return int rows changed: none when the hour has no row for the key yet */
    private function raise(string $table, array $key, array $add, array $max): int
    {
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

        return $this->telescopeQuery($table)->where($key)->update($changes);
    }
}
