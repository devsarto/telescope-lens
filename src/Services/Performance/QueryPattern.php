<?php

namespace DevSarto\TelescopeLens\Services\Performance;

/**
 * The pattern a statement is counted under on the Queries page, and the only form of it the
 * rollup stores: no value in it, and any number of rows the same pattern.
 *
 * Most statements reach the database with their values bound (`?`), but raw SQL can carry
 * them inline (`where email = 'a@b.c'`, `where id = 42`). Kept as they are, each value would
 * be its own row every hour, and the value itself would be stored outside Telescope's pruning
 * and hiding. So quoted strings and numbers become `?`, a list of them `(?…)`, and the rows
 * of a multi-row insert `(?…), …`.
 */
final class QueryPattern
{
    public const MAX_LENGTH = 1000;

    public static function of(string $sql): string
    {
        // Quoted strings, with '' or \' inside. Double quotes are left: they name identifiers.
        $sql = preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/s", '?', $sql) ?? $sql;
        // Numbers standing alone, not the digits of a name (users2, "h0", t1.id, $1).
        $sql = preg_replace('/(?<![\w.$"`\]])\d+(?:\.\d+)?(?![\w"`\[])/', '?', $sql) ?? $sql;
        $sql = preg_replace('/\(\s*\?(?:\s*,\s*\?)+\s*\)/', '(?…)', $sql) ?? $sql;
        $sql = preg_replace('/(\(\?…\)|\(\s*\?\s*\))(?:\s*,\s*(?:\(\?…\)|\(\s*\?\s*\)))+/', '$1, …', $sql) ?? $sql;

        return mb_substr(trim(preg_replace('/\s+/', ' ', $sql) ?? $sql), 0, self::MAX_LENGTH);
    }
}
