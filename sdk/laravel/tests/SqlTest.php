<?php

namespace Lens\Laravel\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Lens\Laravel\Sql;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class SqlTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function statements(): array
    {
        return [
            'bound'             => ['mysql', 'select * from `users` where `id` = ? and "a" is null', 'select * from `users` where `id` = ? and ? is null'],
            'names in quotes'   => ['pgsql', 'select * from "users" where "2fa" = $1 and t1.id2 = :id', 'select * from "users" where "2fa" = $1 and t1.id2 = :id'],
            'written in'        => ['sqlite', "select * from users where email = 'jane''s' and age > 42.5 limit 15 offset 30", 'select * from users where email = ? and age > ? limit ? offset ?'],
            'list'              => ['mysql', 'select * from `a` where `a`.`id` in (1, 2, 3) and b in (?, ?)', 'select * from `a` where `a`.`id` in (?, ...) and b in (?, ...)'],
            'rows'              => ['mysql', 'insert into `a` (`b`, `c`) values (?, ?), (?, ?), (?, ?)', 'insert into `a` (`b`, `c`) values (?, ...)'],
            'one in a list'     => ['mysql', 'select * from `a` where `b` in (?) and `c` not in ( 5 )', 'select * from `a` where `b` in (?, ...) and `c` not in (?, ...)'],
            'one in each row'   => ['mysql', 'insert into `a` (`b`) values (?), (?)', 'insert into `a` (`b`) values (?)'],
            'MySQL escapes'     => ['mysql', "select 'a\\'b', \"c\\\"d\" from t", 'select ?, ? from t'],
            'standard escapes'  => ['pgsql', "select 'C:\\', 'secret' from t", 'select ?, ? from t'],
            'comments'          => ['mysql', "select 1 /* it's */ + 'secret' -- it's\n, 'secret' # it's\n, 5--3", "select ?   + ?  \n, ?  \n, ?--?"],
            'standard comments' => ['pgsql', "select a#>'{b}' --it's\n, 'secret' /* it's", "select a#>?  \n, ?"],
            'no comments'       => ['pgsql', "select '--', 'secret', \"it's\", 'secret', '/*', 'secret'", "select ?, ?, \"it's\", ?, ?, ?"],
            'PostgreSQL texts'  => ['pgsql', "select E'it\\'s', 'secret', \$\$it's\$\$, 'secret', \$a\$it's \$\$\$a\$, 'secret' where b = \$1", 'select ?, ?, ?, ?, ?, ? where b = $1'],
            'unknown'           => ['', 'select "secret", \'secret\' from `a`', 'select ?, ? from `a`'],
            'unknown escapes'   => ['', "select 'it\\'s secret'", '(not sent: the values in it could not be found)'],
            'cut'               => ['mysql', "insert into a values ('one', 'tw", 'insert into a values (?, ?'],
        ];
    }

    #[DataProvider('statements')]
    public function test_a_statement_has_no_values(string $driver, string $sql, string $clean): void
    {
        self::assertSame($clean, Sql::statement($sql, $driver));
        self::assertSame($clean, Sql::statement($clean, $driver));
    }

    /** @return array<string, array{string, string}> what the databases say, see also DatabaseTest */
    public static function said(): array
    {
        return [
            'MySQL, duplicate' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'O'Neil for key 'x' for key 'users.email'",
                "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '?' for key 'users.email'"],
            'MySQL, type' => ["SQLSTATE[HY000]: General error: 1366 Incorrect integer value: 'secret' for column 'age' at row 1",
                "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: '?' for column 'age' at row 1"],
            'MySQL, truncated' => ["SQLSTATE[22007]: Invalid datetime format: 1292 Truncated incorrect DOUBLE value: 'secret'",
                "SQLSTATE[22007]: Invalid datetime format: 1292 Truncated incorrect DOUBLE value: '?'"],
            'MySQL, syntax' => ["SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual for the right syntax to use near 'secret' at line 1",
                "SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual for the right syntax to use near '?' at line 1"],
            'MySQL, column' => ["SQLSTATE[42S22]: Column not found: 1054 Unknown column 'secret' in 'where clause'",
                "SQLSTATE[42S22]: Column not found: 1054 Unknown column '?' in 'where clause'"],
            'MySQL, text' => ["SQLSTATE[HY000]: General error: 1300 Invalid utf8mb4 character string: 'secret'",
                "SQLSTATE[HY000]: General error: 1300 Invalid utf8mb4 character string: '?'"],
            'MySQL, names stay' => ["SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'name' at row 1",
                "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'name' at row 1"],
            'PostgreSQL, duplicate' => ["SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email\"\nDETAIL:  Key (lower(email))=(a) (b@c.d) already exists.",
                "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email\"\nDETAIL:  Key (lower(email))=(?) already exists."],
            'PostgreSQL in German' => ["SQLSTATE[23505]: Unique violation: 7 FEHLER:  doppelter Schlüsselwert verletzt Unique-Constraint »users_email«\nDETAIL:  Schlüssel »(email)=(secret)« existiert bereits.",
                "SQLSTATE[23505]: Unique violation: 7 FEHLER:  doppelter Schlüsselwert verletzt Unique-Constraint »users_email«\nDETAIL:  Schlüssel »(email)=(?)« existiert bereits."],
            'PostgreSQL, row' => ["SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column \"name\" of relation \"users\" violates not-null constraint\nDETAIL:  Failing row contains (1, secret, null).",
                'SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column "name" of relation "users" violates not-null constraint'],
            'PostgreSQL, type' => ["SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type integer: \"sec\nret\"\nCONTEXT:  unnamed portal parameter \$1 = 'sec...'",
                'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type integer: "?"'],
            'PostgreSQL, range' => ['SQLSTATE[22003]: Numeric value out of range: 7 ERROR:  value "99999999999" is out of range for type integer',
                'SQLSTATE[22003]: Numeric value out of range: 7 ERROR:  value "?" is out of range for type integer'],
            'SQLite' => ['SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: users.email',
                'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: users.email'],
            'with the statement' => ["Saving failed: SQLSTATE[HY000]: General error: 1 no such table: x (Connection: mysql, Host: db, Port: 3306, Database: shop, SQL: insert into x values (jane, secret))",
                'Saving failed: SQLSTATE[HY000]: General error: 1 no such table: x'],
            'statement only' => ['Database file does not exist. (Connection: sqlite, SQL: select secret)', 'Database file does not exist.'],
            'not SQL' => ["Incorrect value: 'x'", "Incorrect value: 'x'"],
        ];
    }

    #[DataProvider('said')]
    public function test_a_message_has_no_values(string $text, string $clean): void
    {
        self::assertSame($clean, Sql::message($text));
        self::assertSame($clean, Sql::message($clean));
    }

    public function test_the_bound_values_are_known_in_any_language(): void
    {
        $e = new QueryException('testing', 'select ?', ['jane'], new PDOException("SQLSTATE[23000]: 1062 Doppelter Eintrag 'jane' für Schlüssel 'users.email'"));
        self::assertSame("SQLSTATE[23000]: 1062 Doppelter Eintrag '?' für Schlüssel 'users.email' (SQL: select ?)", Sql::error($e));
    }

    public function test_the_driver_is_known_from_the_connection(): void
    {
        $name = 'testing::read';
        $e = new QueryException($name, 'select "a", \'x\'', [], new PDOException('SQLSTATE[HY000]: broken'));
        self::assertSame('SQLSTATE[HY000]: broken (SQL: select "a", ?)', Sql::error($e));
        DB::connection('testing');
        config(['database.connections.testing' => null]);   // one that was made while running is not in there
        self::assertSame('SQLSTATE[HY000]: broken (SQL: select "a", ?)', Sql::error($e));
        $e = new QueryException('gone', 'select "a"', [], new PDOException('SQLSTATE[HY000]: broken'));
        self::assertSame('SQLSTATE[HY000]: broken (SQL: select ?)', Sql::error($e));
    }

    public function test_an_sql_error_never_carries_a_value(): void
    {
        $row = ['email' => 'jane doe, main street', 'password' => '$2y$12$abcdefghijk'];
        DB::table('users')->insert($row);
        Route::get('/sql', static function () use ($row): never {
            try {
                DB::table('users')->insert($row);
            } catch (QueryException $e) {
                Log::error('Saving failed: ' . $e->getMessage());
                report($e);
                throw new RuntimeException('Order failed: ' . $e->getMessage(), 0, $e);
            }
        });
        $this->get('/sql')->assertStatus(500);
        $line = file_get_contents($this->inbox . '/inbox.ndjson');
        self::assertStringNotContainsString('jane', $line);
        self::assertStringNotContainsString('$2y', $line);

        $m = $this->message();
        self::assertSame(['Illuminate\\Database\\UniqueConstraintViolationException', 'RuntimeException', 'log.error'], array_column($m['errors'], 'class'));
        self::assertSame('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: users.email (SQL: insert into "users" ("email", "password") values (?, ...))', $m['errors'][0]['message']);
    }
}
