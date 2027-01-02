<?php

namespace Lens\Laravel\Tests;

use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Routing\RedirectController;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Lens\Inbox;
use Lens\Laravel\RecordRequest;
use Lens\Laravel\UserAgent;
use Lens\Laravel\Work;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class RequestTest extends TestCase
{
    public function test_the_code_that_answers_it_is_known(): void
    {
        Route::get('/old', [RedirectController::class, '__invoke']);
        Route::get('/closure', static fn (): string => 'ok');
        $this->get('/old');
        self::assertStringStartsWith(RedirectController::class, $this->message()['facts']['action']);
        $this->get('/closure')->assertOk();
        self::assertArrayNotHasKey('action', $this->message()['facts']);
    }

    public function test_a_visitor_who_is_not_signed_in_is_counted_without_the_address(): void
    {
        Route::get('/closure', static fn (): string => 'ok');
        $sent = function (string $address): array {
            $this->withServerVariables(['REMOTE_ADDR' => $address])->get('/closure')->assertOk();

            return $this->message();
        };
        [$first, $again, $other] = [$sent('203.0.113.7'), $sent('203.0.113.7'), $sent('203.0.113.8')];
        self::assertMatchesRegularExpression('/^guest:[0-9a-f]{16}$/', $first['user']);
        self::assertSame($first['user'], $again['user']);
        self::assertNotSame($first['user'], $other['user']);
        self::assertStringNotContainsString('203.0.113', json_encode($first));
        config(['app.key' => 'another key']);
        self::assertNotSame($first['user'], $sent('203.0.113.7')['user']);
    }

    #[DataProvider('agents')]
    public function test_the_family_of_the_browser_is_known(string $agent, string $browser, string $os): void
    {
        self::assertSame(['browser' => $browser, 'os' => $os], UserAgent::facts($agent));
    }

    public static function agents(): array
    {
        return [
            ['Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'Firefox', 'Linux'],
            ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36', 'Chrome', 'Windows'],
            ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0', 'Edge', 'Windows'],
            ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Safari/605.1.15', 'Safari', 'macOS'],
            ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/140.0.0.0 Mobile/15E148 Safari/604.1', 'Chrome', 'iOS'],
            ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Bot', 'Other'],
            ['curl/8.23.0', 'HTTP client', 'Other'],
            ['something', 'Other', 'Other'],
        ];
    }

    public function test_each_request_has_its_own_peak_of_memory(): void
    {
        Route::get('/much', static fn (): int => strlen(str_repeat('x', 64 << 20)));
        Route::get('/little', static fn (): string => 'ok');
        $this->get('/much')->assertOk();
        $much = $this->message()['facts']['memory_mb'];
        $this->get('/little')->assertOk();
        $little = $this->message()['facts']['memory_mb'];
        self::assertGreaterThan(64, $much);
        self::assertGreaterThan(0, $little);
        self::assertLessThan($much - 32, $little);
    }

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
        self::assertSame(['environment' => 'testing', 'host' => gethostname(), 'language' => 'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'framework' => 'Laravel ' . implode('.', array_slice(explode('.', app()->version()), 0, 2)), 'sdk' => ['name' => 'lens-laravel', 'version' => '2.0.0-dev']], $m['app']);
        self::assertStringStartsWith('guest:', $m['user']);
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

    public function test_times_are_in_milliseconds_and_added_up(): void
    {
        Route::get('/times', static function (): string {
            foreach ([1.5, 2.25] as $ms) {
                event(new QueryExecuted('select 1', [], $ms, DB::connection()));
            }
            $response = new ClientResponse(new PsrResponse(204));
            $response->transferStats = new TransferStats(new PsrRequest('GET', '/'), null, 0.25);
            event(new ResponseReceived(new ClientRequest(new PsrRequest('GET', 'https://api.example.com/a#b')), $response));
            usleep(20_000);

            return 'ok';
        });
        $this->get('/times');
        $m = $this->message();
        self::assertSame(3.75, $m['queries'][0]['ms']);
        self::assertSame([1.5, 2.25, 250], array_column($m['timeline'], 'ms'));
        // "at" is when it began: 250 ms before it ended, and here that is before the request.
        self::assertEqualsWithDelta(-250, $m['timeline'][2]['at'], $m['ms'] + 1);
        self::assertGreaterThanOrEqual(20, $m['ms']);
        self::assertLessThan(2000, $m['ms']);
        self::assertSame('GET https://api.example.com/a 204', $m['timeline'][2]['text']);
    }

    public function test_it_is_the_outermost_middleware(): void
    {
        // Laravel's own ones answer some requests themselves, such as this one of a browser.
        config(['cors' => ['paths' => ['*'], 'allowed_methods' => ['*'], 'allowed_origins' => ['*'], 'allowed_headers' => ['*'], 'allowed_origins_patterns' => [], 'exposed_headers' => [], 'max_age' => 0, 'supports_credentials' => false]]);
        $this->call('OPTIONS', '/orders', server: ['HTTP_ORIGIN' => 'https://example.com', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'])->assertNoContent();
        self::assertSame('OPTIONS (no route)', $this->message()['name']);
    }

    public function test_a_secret_in_the_path_is_masked_by_the_name_of_its_parameter(): void
    {
        Route::get('/invite/{team}/{token}', static fn (): string => 'ok');
        Route::get('/file-{accessToken}.pdf', static fn (): string => 'ok');
        $this->get('/invite/blue/ab%20c-1');
        $this->get('/file-xyz.pdf');
        $this->get('/invite/blue');
        self::assertSame(['/invite/blue/[redacted]', '/file-[redacted].pdf', '/invite/blue'], array_column($this->messages(), 'path'));
    }

    public function test_a_secret_in_the_path_is_masked_by_its_column(): void
    {
        Schema::table('users', static fn ($table) => $table->string('remember_token')->default('tok-12345678'));
        DB::table('users')->insert(['email' => 'a@example.com', 'password' => 'x']);
        Route::get('/leave/{user:remember_token}', static fn (TestUser $user): string => 'ok')->middleware(SubstituteBindings::class);
        Route::get('/reset/{token:id}', static fn (TestUser $token): string => 'ok')->middleware(SubstituteBindings::class);
        $this->get('/leave/tok-12345678')->assertOk();
        $this->get('/reset/1')->assertOk();
        self::assertSame(['/leave/[redacted]', '/reset/[redacted]'], array_column($this->messages(), 'path'));
    }

    public function test_a_secret_in_the_path_is_masked_in_errors_and_logs_too(): void
    {
        Route::get('/join/{token}/{pin_token}', static function (string $token): never {
            Log::info("joining with {$token} at step 12");
            throw new RuntimeException("no invitation {$token}, 12 tries");
        });
        $this->get('/join/blue-green-red/12');
        $m = $this->message();
        self::assertSame('/join/[redacted]/[redacted]', $m['path']);
        self::assertSame('no invitation [redacted], 12 tries', $m['errors'][0]['message']);
        self::assertSame('info: joining with [redacted] at step 12', $m['timeline'][0]['text']);
    }

    public function test_an_error_page_may_take_more_room_than_others(): void
    {
        Route::get('/a', static fn (): string => 'ok');
        Route::get('/e', static fn (): never => throw new RuntimeException('e'));
        $this->get('/a');
        $this->messages();
        $file = fopen($this->inbox . '/' . Inbox::FILE, 'w');
        ftruncate($file, 64 * 1024 * 1024);
        $this->get('/a');
        $this->get('/e');
        report(new RuntimeException('outside'));
        self::assertSame('m', file_get_contents($this->inbox . '/' . Inbox::DROPPED));
        unlink($this->inbox . '/' . Inbox::DROPPED);
        file_put_contents($this->inbox . '/' . Inbox::FILE, file_get_contents($this->inbox . '/' . Inbox::FILE, offset: 64 * 1024 * 1024));
        self::assertSame(['request', 'error'], array_column($this->messages(), 'kind'));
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
        self::assertStringStartsWith('guest:', $this->message()['user']);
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
        self::assertStringStartsWith('guest:', $m['user']);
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
                DB::getEventDispatcher()->dispatch(new QueryExecuted("select {$i} as c{$i}", [], 0.1, DB::connection()));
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
        self::assertSame(range(0, 9), array_column(array_filter($m['timeline'], static fn (array $step): bool => $step['type'] === 'error'), 'ref'));

        $before = memory_get_usage();
        $work   = new Work([], 0);
        for ($i = 0; $i < 5000; $i++) {
            $work->query("select {$i}" . str_repeat(' ', 1000), 1.0, 'sqlite');
        }
        self::assertLessThan(3_000_000, memory_get_usage() - $before);
        unset($work);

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
