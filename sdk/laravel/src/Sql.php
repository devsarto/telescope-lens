<?php

namespace Lens\Laravel;

use Illuminate\Database\QueryException;

/**
 * Takes values out of SQL and out of what databases say about it. A value can be anything: a name,
 * a password hash, a token. Mask knows only what looks like a secret, so here none is kept.
 */
final class Sql
{
    private const MAX_BYTES = 16_000;

    private const NOT_SENT = '(not sent: the values in it could not be found)';

    /*
     * What to look for in a statement, from left to right: a quote in a comment does not begin a text, and
     * "--" in a text does not begin a comment. A text or a comment without its end was cut.
     * (*SKIP)(*FAIL) keeps what stands before it: names.
     */
    private const COMMENT       = '\/\*(?:[^*]++|\*(?!\/))*+(?:\*\/)?';
    private const BACKTICK_NAME = '`(?:[^`]++|``)*+`?(*SKIP)(*FAIL)';

    /** Only MySQL has \' in every text, and texts in double quotes. */
    private const MYSQL = '/' . self::COMMENT . '|--(?=\s|$)[^\n]*+|#[^\n]*+|' . self::BACKTICK_NAME
        . '|\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'?|"(?:[^"\\\\]++|\\\\.|"")*+"?/s';

    /** Elsewhere \' is only in E'...', and PostgreSQL has $$...$$ and $any$...$any$ too. */
    private const TEXT = self::COMMENT . '|--[^\n]*+|' . self::BACKTICK_NAME
        . '|(?<!\w)E\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'?|\'(?:[^\']++|\'\')*+\'?|(?<![\w$])\$((?:[a-z_]\w*+)?+)\$.*?(?:\$\1\$|\z)';
    private const STANDARD = '/' . self::TEXT . '|"(?:[^"]++|"")*+"?(*SKIP)(*FAIL)/is';
    private const UNKNOWN  = '/' . self::TEXT . '|"(?:[^"]++|"")*+"?/is';   // a name or a text

    /** The last part of Laravel's message: the statement, with the values in it. */
    private const LARAVEL = '/ \((?:Connection: [^\r\n]{0,1000}?, )?SQL: .*/s';

    /** Values in the messages of the databases. A value can have quotes and new lines in it. */
    private const VALUES = [
        // MySQL: Duplicate entry 'x' for key 'users_email_unique'. Incorrect integer value: 'x' for column 'age' at row 1
        '/\'.*\'(?= for (?:key|column|function)\b)/s'        => "'?'",
        // MySQL: Truncated incorrect DOUBLE value: 'x'. Invalid utf8mb4 character string: 'x'
        '/(?<=value: |string: )\'(?!\?\').*\'/s'             => "'?'",
        // MySQL: BIGINT UNSIGNED value is out of range in '(`shop`.`products`.`stock` - 5)'
        '/(?<= out of range in )\'.*\'/s'                    => "'?'",
        // MySQL: Unknown column 'x' in 'where clause'. A text without quotes is taken for a column.
        '/(?<=Unknown column )\'.*\'(?= in \')/s'            => "'?'",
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
        $isKnown = $isMySql || in_array($driver, ['pgsql', 'sqlite', 'sqlsrv'], true);
        if (! $isKnown && strpbrk($sql, '\\#') !== false) {
            return self::NOT_SENT;   // where a text or a comment ends depends on the database
        }
        $sql = preg_replace_callback(
            $isMySql ? self::MYSQL : ($isKnown ? self::STANDARD : self::UNKNOWN),
            static fn (array $match): string => str_contains('/-#', $match[0][0]) ? ' ' : '?',
            $sql,
        );
        $sql = $sql === null ? null : preg_replace([
            // A number, but not in a name (users2, "2fa", $1).
            '/(?<![\w.$"`\]:])\d++(?:\.\d++)?(?![\w"`\[])/',
            '/\(\s*+\?(?:\s*+,\s*+\?)++\s*+\)/',
            // One value in a list and many, one new row and many: it is the same statement, and its error the same problem.
            '/\bin\s*+\(\s*+\?\s*+\)/i',
            '/(\((?:\?|\?, \.\.\.)\))(?:\s*+,\s*+\((?:\?|\?, \.\.\.)\))++/',
        ], ['?', '(?, ...)', 'in (?, ...)', '$1'], $sql);

        return $sql === null ? self::NOT_SENT : trim($sql);
    }

    /** What the database said, and the statement. */
    public static function error(QueryException $e): string
    {
        $said = $e->getPrevious()?->getMessage() ?? $e->getMessage();

        return self::message($said, $e->getBindings()) . ' (SQL: ' . self::statement(substr($e->getSql(), 0, self::MAX_BYTES), self::driverOf($e)) . ')';
    }

    private static function driverOf(QueryException $e): ?string
    {
        $name = explode('::', (string) $e->getConnectionName())[0];   // "mysql::read"
        $open = app('db')->getConnections();

        return isset($open[$name]) ? $open[$name]->getDriverName() : config("database.connections.{$name}.driver");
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
            return 'SQLSTATE: ' . self::NOT_SENT;
        }
        // PostgreSQL goes on with the whole row, the parameters and the statement. Only which key it was is kept.
        [$first, $more] = [...explode("\n", $text, 2), ''];

        return $first . (preg_match('/^.*\)=\(\?\).*$/m', $more, $match) === 1 ? "\n" . $match[0] : '');
    }
}
