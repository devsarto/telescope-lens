<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class RequestTest extends TestCase
{
    public function test_a_request_is_one_message(): void
    {
        Http::fake(['api.example.com/*' => Http::response('', 402)]);
        Route::post('/orders/{id}', static function (): string {
            DB::table('users')->where('email', 'jane@example.com')->get();
            foreach ([1, 2, 3] as $id) {
                DB::table('users')->find($id);
            }
            Log::warning('stock is low, tell jane@example.com');
            Http::post('https://api.example.com/charges?key=abc', ['a' => 1]);

            return 'ok';
        });
        $before = (int) (microtime(true) * 1000);
        $this->post('/orders/7?page=2', ['coupon' => 'SPRING', 'password' => 'hunter2'])->assertOk();

        $m = $this->message();
        self::assertSame('request', $m['kind']);
        self::assertSame('POST /orders/{id}', $m['name']);
        self::assertSame('/orders/7', $m['path']);
        self::assertSame('ok', $m['outcome']);
        self::assertSame(200, $m['status']);
        self::assertGreaterThanOrEqual($before, $m['time']);
        self::assertLessThan(5000, $m['ms']);
        self::assertSame(['coupon' => 'SPRING', 'password' => '[redacted]', 'page' => '2'], $m['input']);
        self::assertSame(['environment' => 'testing', 'sdk' => ['name' => 'lens-laravel', 'version' => '2.0.0-dev']], $m['app']);
        self::assertArrayNotHasKey('user', $m);
        self::assertArrayNotHasKey('errors', $m);
        self::assertArrayNotHasKey('details_dropped', $m);

        self::assertSame(['select * from "users" where "email" = ?', 'select * from "users" where "id" = ? limit ?'], array_column($m['queries'], 'sql'));
        self::assertSame([1, 3], array_column($m['queries'], 'n'));
        self::assertSame(['query', 'query', 'query', 'query', 'log', 'http'], array_column($m['timeline'], 'type'));
        self::assertSame([0, 1, 1, 1], array_column($m['timeline'], 'ref'));
        self::assertSame(['warning: stock is low, tell [email]', 'POST https://api.example.com/charges 402'], array_column($m['timeline'], 'text'));
        self::assertGreaterThanOrEqual(0, $m['timeline'][0]['at']);
        self::assertLessThanOrEqual($m['ms'], $m['timeline'][5]['at']);
    }

    public function test_a_request_without_a_route_does_not_make_new_names(): void
    {
        Route::get('/only-get', static fn (): string => 'ok');
        $this->get('/wp-login.php')->assertNotFound();
        $this->post('/only-get')->assertStatus(405);
        $this->call('HACK', '/anything')->assertNotFound();

        $messages = $this->messages();
        self::assertSame(['GET (no route)', 'POST (no route)', 'OTHER (no route)'], array_column($messages, 'name'));
        self::assertSame('/wp-login.php', $messages[0]['path']);
        self::assertSame('ok', $messages[0]['outcome']);
    }

    /** @return list<array{array<string, string>, ?string}> */
    public static function traces(): array
    {
        $id = '4bf92f3577b34da6a3ce929d0e0e4736';

        return [
            [['traceparent' => "00-{$id}-00f067aa0ba902b7-01"], $id],
            [['traceparent' => "01-{$id}-00f067aa0ba902b7-01-more"], $id],
            [['sentry-trace' => "{$id}-00f067aa0ba902b7-1"], $id],
            [['sentry-trace' => "{$id}-00f067aa0ba902b7"], $id],
            [['traceparent' => 'nonsense', 'sentry-trace' => "{$id}-00f067aa0ba902b7-0"], $id],
            [[], null],
            [['traceparent' => "ff-{$id}-00f067aa0ba902b7-01"], null],
            [['traceparent' => "00-{$id}-0000000000000000-01"], null],
            [['traceparent' => '00-' . str_repeat('0', 32) . '-00f067aa0ba902b7-01'], null],
            [['traceparent' => strtoupper("00-{$id}-00f067aa0ba902b7-01")], null],
            [['sentry-trace' => "{$id}\n"], null],
        ];
    }

    #[DataProvider('traces')]
    public function test_the_trace_comes_from_the_caller_or_is_new(array $headers, ?string $trace): void
    {
        $this->get('/', $headers);
        $m = $this->message();
        $trace === null
            ? self::assertStringNotContainsString('4bf92f3577b34da6', $m['trace'])
            : self::assertSame($trace, $m['trace']);
    }

    public function test_the_user_is_read_without_a_query(): void
    {
        DB::table('users')->insert(['email' => 'jane@example.com', 'password' => 'x']);
        config(['auth.providers.users.model' => TestUser::class]);
        Route::get('/me', static fn (): string => (string) Auth::id())->middleware('web');
        Route::get('/open', static fn (): string => 'ok')->middleware('web');

        $session = [Auth::guard('web')->getName() => 1];
        $this->withSession($session)->get('/me')->assertContent('1');
        $m = $this->message();
        self::assertSame('1', $m['user']);
        self::assertSame(1, $m['queries'][0]['n']);

        // This page never asks who it is. Lens does not ask either.
        Auth::forgetGuards();
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        Auth::guard();
        $this->withSession($session)->get('/open')->assertOk();
        self::assertArrayNotHasKey('user', $this->message());
        self::assertSame(0, $count);
    }

    public function test_a_user_that_cannot_be_read_costs_only_the_user(): void
    {
        Route::get('/me', static function (): string {
            Auth::setUser(new class extends User {
                public function getAuthIdentifier()
                {
                    DB::table('users')->get();
                    throw new RuntimeException('no id');
                }
            });

            return 'ok';
        });
        $this->get('/me')->assertOk();
        $m = $this->message();
        self::assertArrayNotHasKey('user', $m);
        self::assertArrayNotHasKey('queries', $m);
        self::assertSame([], $this->messages());
    }

    public function test_a_request_inside_another_is_part_of_it(): void
    {
        Route::get('/inner', static fn () => DB::table('users')->count());
        Route::get('/outer', static function () {
            $kernel = app(Kernel::class);
            $inner  = Request::create('/inner');
            $answer = $kernel->handle($inner);
            $kernel->terminate($inner, $answer);
            DB::table('users')->count();

            return 'ok';
        });
        $this->get('/outer')->assertOk();
        $m = $this->message();
        self::assertSame('GET /outer', $m['name']);
        self::assertSame(2, $m['queries'][0]['n']);
    }

    public function test_what_happens_after_the_response_is_seen(): void
    {
        Route::get('/later', static function (): string {
            \Illuminate\Support\defer(static fn () => DB::table('users')->count());

            return 'ok';
        });
        $this->get('/later')->assertOk();
        self::assertCount(1, $this->message()['queries']);
    }

    public function test_every_request_starts_empty(): void
    {
        Route::get('/a', static function (): never {
            DB::table('users')->count();
            throw new RuntimeException('a');
        });
        Route::get('/b', static fn (): string => 'ok');
        $this->get('/a')->assertStatus(500);
        $this->get('/b')->assertOk();
        [$a, $b] = $this->messages();
        self::assertCount(1, $a['errors']);
        self::assertSame([], array_intersect_key($b, ['errors' => 1, 'queries' => 1, 'timeline' => 1]));
        self::assertNotSame($a['trace'], $b['trace']);

        // Between requests nothing is kept.
        DB::table('users')->count();
        Log::info('between');
        $this->get('/b');
        self::assertArrayNotHasKey('timeline', $this->message());
    }

    public function test_memory_does_not_grow(): void
    {
        Route::get('/busy', static function (): string {
            for ($i = 0; $i < 3000; $i++) {
                DB::getEventDispatcher()->dispatch(new \Illuminate\Database\Events\QueryExecuted("select {$i} as c{$i}", [], 0.1, DB::connection()));
            }
            for ($i = 0; $i < 30; $i++) {
                report(new RuntimeException("number {$i}"));
            }

            return 'ok';
        });
        config(['logging.default' => 'null']);
        // Laravel's own test helper listens to this one, and keeps every exception.
        $this->app['events']->forget(\Illuminate\Log\Events\MessageLogged::class);
        $this->get('/busy')->assertOk();
        $m = $this->message();
        self::assertTrue($m['details_dropped']);
        self::assertSame('select ? as c2999', end($m['queries'])['sql']);
        self::assertSame('number 29', end($m['errors'])['message']);
        self::assertSame(count($m['errors']) - 1, end($m['timeline'])['ref']);

        for ($i = 0; $i < 20; $i++) {
            $this->get('/busy');
        }
        gc_collect_cycles();
        $before = memory_get_usage();
        for ($i = 0; $i < 50; $i++) {
            $this->get('/busy');
        }
        gc_collect_cycles();
        self::assertLessThan(150_000, memory_get_usage() - $before);
        $this->messages();
    }

    public function test_paths_to_ignore(): void
    {
        Route::get('/admin/{page}', static function (): never {
            throw new RuntimeException('not sent');
        });
        $this->get('/admin/users')->assertStatus(500);
        $this->get('/up');
        self::assertSame([], $this->messages());
        $this->get('/upper');
        self::assertCount(1, $this->messages());
    }

    public function test_a_folder_that_cannot_be_made_is_no_problem_for_the_application(): void
    {
        file_put_contents($this->inbox, 'a file');
        Route::get('/a', static fn (): string => 'ok');
        $this->get('/a')->assertOk();
        self::assertSame('a file', file_get_contents($this->inbox));
        unlink($this->inbox);
    }
}

final class TestUser extends User
{
    protected $table = 'users';
}
