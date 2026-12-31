<?php

namespace Lens\Laravel\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lens\Laravel\Sql;
use PHPUnit\Framework\Attributes\DataProvider;

/** Makes real databases complain about a value, to see how they say it. Needs LENS_MYSQL_PORT and LENS_PGSQL_PORT. */
final class DatabaseTest extends TestCase
{
    private const VALUE = "zebra's \"zebra') for key 'zebra\nzebra";

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    #[DataProvider('drivers')]
    public function test_no_value_is_in_the_message(string $driver): void
    {
        $this->connect($driver);
        Schema::dropIfExists('lens_child');
        Schema::dropIfExists('lens_test');
        Schema::create('lens_test', static function ($table): void {
            $table->id();
            $table->string('email', 60)->unique();
            $table->string('token', 60);
            $table->integer('age')->nullable();
            $table->date('born')->nullable();
            $table->unique(['token', 'age']);
        });
        Schema::create('lens_child', static function ($table): void {
            $table->id();
            $table->string('email', 60);
            $table->foreign('email')->references('email')->on('lens_test');
        });
        $row   = ['email' => self::VALUE, 'token' => self::VALUE, 'age' => 7777];
        $table = static fn () => DB::table('lens_test');
        $quote = static fn (): string => DB::getPdo()->quote(self::VALUE);
        $table()->insert($row);

        $said = [];
        foreach ([
            'duplicate'      => static fn () => $table()->insert($row),
            'two columns'    => static fn () => $table()->insert(['email' => 'other'] + $row),
            'null'           => static fn () => $table()->insert(['token' => null] + $row),
            'too long'       => static fn () => $table()->insert(['email' => str_repeat('zebra', 50)] + $row),
            'not a number'   => static fn () => $table()->insert(['email' => 'b', 'age' => self::VALUE] + $row),
            'too high'       => static fn () => $table()->insert(['email' => 'c', 'age' => '77777777777777'] + $row),
            'not a date'     => static fn () => $table()->insert(['email' => 'd', 'token' => 'd', 'born' => self::VALUE] + $row),
            'no parent'      => static fn () => DB::table('lens_child')->insert(['email' => self::VALUE]),
            'comparison'     => static fn () => $table()->where('age', self::VALUE)->update(['age' => 1]),
            'calculation'    => static fn () => $table()->whereRaw('cast(? as integer) = 1', [self::VALUE])->get(),
            'no column'      => static fn () => $table()->whereRaw('missing = ?', [self::VALUE])->get(),
            'syntax'         => static fn () => DB::select('select * from lens_test where email = ' . $quote() . ' oops oops'),
            'written in'     => static fn () => DB::statement('insert into lens_test (email, token) values (' . $quote() . ', ' . $quote() . ')'),
            'odd quote'      => static fn () => DB::select("select * from lens_test where email = 'zebra"),
        ] as $name => $work) {
            try {
                $work();
            } catch (QueryException $e) {
                foreach ([Sql::error($e), Sql::message('Saving failed: ' . $e->getMessage()), Sql::message($e->getPrevious()->getMessage())] as $clean) {
                    self::assertStringNotContainsString('7777', $clean, $name);
                    self::assertStringNotContainsString('zebra', $clean, $name);
                }
                self::assertStringContainsString('SQLSTATE[', $clean);
                $said[$name] = $clean;
            }
        }
        if (getenv('LENS_SHOW') !== false) {
            print_r($said);
        }
        self::assertMatchesRegularExpression('/lens_test\.(email|lens_test_token_age_unique)|\(token, age\)=/', $said['duplicate'], 'What was duplicate must still be there.');
        self::assertStringContainsString('missing', $said['no column']);
        self::assertGreaterThanOrEqual($driver === 'sqlite' ? 5 : 11, count($said));
    }

    private function connect(string $driver): void
    {
        if ($driver === 'sqlite') {
            DB::statement('pragma foreign_keys = on');

            return;
        }
        $port = getenv('LENS_' . strtoupper($driver) . '_PORT');
        if ($port === false) {
            self::markTestSkipped("No {$driver} to test with.");
        }
        config(['database.default' => 'real', 'database.connections.real' => [
            'driver' => $driver, 'host' => '127.0.0.1', 'port' => $port, 'database' => 'lens', 'username' => 'lens', 'password' => 'lens',
            'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8', 'prefix' => '',
        ]]);
    }
}
