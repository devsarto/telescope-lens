<?php

namespace Lens\Laravel;

use Illuminate\Database\QueryException;

/**
 * Takes values out of SQL and out of what databases say about it. A value can be anything: a name,
 * a password hash, a token. Mask knows only what looks like a secret, so here none is kept.
 */
final class Sql
{
    /** The last part of Laravel's message: the statement, with the values in it. */
    private const LARAVEL = '/ \((?:Connection: [^\r\n]{0,1000}?, )?SQL: .*/s';

    /** Values in the messages of the databases. A value can have quotes and new lines in it. */
    private const VALUES = [
        // MySQL: Duplicate entry 'x' for key 'users_email_unique'. Incorrect integer value: 'x' for column 'age' at row 1
        '/\'.*\'(?= for (?:key|column|function)\b)/s'        => "'?'",
        // MySQL: Truncated incorrect DOUBLE value: 'x'
        '/(?<=value: )\'(?!\?\').*\'/s'                      => "'?'",
        // MySQL: BIGINT UNSIGNED value is out of range in '(`shop`.`products`.`stock` - 5)'
        '/(?<= out of range in )\'.*\'/s'                    => "'?'",
        // All three: syntax error at or near "x"
        '/(?<=near )(["\']).*\1/s'                           => '$1?$1',
        // PostgreSQL: Key (email)=(x) already exists.
        '/\)=\(.*\)/s'                                       => ')=(?)',
        // PostgreSQL: invalid input syntax for type integer: "x". SQLite: unrecognized token: "x". Other languages have other quotes.
        '/(?<=: )(?:"|«|»|„).*(?:"|«|»|“)/s'                 => '"?"',
        // PostgreSQL: value "x" is out of range for type integer
        '/(?<=value )".*"(?= is out of range| for )/s'       => '"?"',
    ];

    /** One statement with placeholders, whatever values, or how many of them, were written into it. */
    public static function statement(string $sql, ?string $driver): string
    {
        $isMySql = $driver === 'mysql' || $driver === 'mariadb';
        $sql     = preg_replace([
            // Text. Only MySQL has \' in it, and text in double quotes: elsewhere those are names.
            // Without its closing quote it was cut.
            $isMySql ? '/\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'?|"(?:[^"\\\\]++|\\\\.|"")*+"?/s' : '/\'(?:[^\']++|\'\')*+\'?/',
            // A number, but not in a name (users2, "2fa", $1).
            '/(?<![\w.$"`\]:])\d++(?:\.\d++)?(?![\w"`\[])/',
            '/\(\s*+\?(?:\s*+,\s*+\?)++\s*+\)/',
            '/(\((?:\?|\?, \.\.\.)\))(?:\s*+,\s*+\((?:\?|\?, \.\.\.)\))++/',
        ], ['?', '?', '(?, ...)', '$1, ...'], $sql);

        return $sql ?? '(a statement that could not be cleaned)';
    }

    /** What the database said, and the statement. */
    public static function error(QueryException $e): string
    {
        $driver = config('database.connections.' . $e->getConnectionName() . '.driver');
        $said   = $e->getPrevious()?->getMessage() ?? $e->getMessage();

        return self::message($said, $e->getBindings()) . ' (SQL: ' . self::statement(substr($e->getSql(), 0, 16_000), $driver) . ')';
    }

    /** Any text, without the values when it came from a database: applications log such messages, and put them in their own. */
    public static function message(string $text, array $bindings = []): string
    {
        if (str_contains($text, 'SQL: ')) {
            $text = (string) preg_replace(self::LARAVEL, '', $text);
        }
        if (! str_contains($text, 'SQLSTATE[')) {
            return $text;
        }
        // A database can speak another language: VALUES does not know its words, but the values are known.
        foreach (array_slice($bindings, 0, 200) as $value) {
            if (is_string($value) && $value !== '') {
                $text = str_replace(["'{$value}'", "\"{$value}\""], ["'?'", '"?"'], $text);
            }
        }
        $text = preg_replace(array_keys(self::VALUES), array_values(self::VALUES), $text);
        if ($text === null) {
            return 'SQLSTATE: the message could not be cleaned';
        }
        // PostgreSQL goes on with the whole row, the parameters and the statement. Only which key it was is kept.
        [$first, $more] = [...explode("\n", $text, 2), ''];

        return $first . (preg_match('/^.*\)=\(\?\).*$/m', $more, $match) === 1 ? "\n" . $match[0] : '');
    }
}
