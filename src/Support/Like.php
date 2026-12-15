<?php

namespace DevSarto\TelescopeLens\Support;

use Illuminate\Database\Query\Builder;

/**
 * "Column contains this text", the same on every database.
 *
 * A plain `LIKE '%…%'` is not: PostgreSQL matches case-sensitively, and both
 * PostgreSQL and MySQL treat a backslash in the pattern as an escape character,
 * so searching for a class name such as `App\Models\User` finds nothing.
 */
class Like
{
    /**
     * @param  string  $column   A column name from the package's own code, never user input.
     * @param  string  $boolean  'and' or 'or'.
     */
    public static function contains(Builder $query, string $column, string $term, string $boolean = 'and'): Builder
    {
        // ILIKE where LIKE is case-sensitive; MySQL and SQLite already ignore case.
        $operator = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        return $query->whereRaw("{$column} {$operator} ? ESCAPE '!'", [static::pattern($term)], $boolean);
    }

    /** `%term%` with the wildcards in the term taken literally. `!` is the escape character. */
    public static function pattern(string $term): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
    }

    /** The term as it appears inside JSON-encoded content (backslashes and quotes escaped). */
    public static function jsonEscaped(string $term): string
    {
        return substr((string) json_encode($term, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1);
    }
}
