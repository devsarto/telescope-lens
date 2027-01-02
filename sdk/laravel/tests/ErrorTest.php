<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Lens\Laravel\Errors;
use Lens\Laravel\Work;
use LogicException;
use RuntimeException;

final class ErrorTest extends TestCase
{
    public function test_an_error_that_nobody_caught(): void
    {
        Route::get('/fail', static function (): never {
            DB::table('users')->count();
            throw new RuntimeException('no stock for jane@example.com', 0, new LogicException('the cause'));
        });
        $this->get('/fail')->assertStatus(500);

        $m = $this->message();
        self::assertSame('failed', $m['outcome']);
        self::assertSame(500, $m['status']);
        self::assertSame(['RuntimeException', 'LogicException'], array_column($m['errors'], 'class'));
        self::assertSame(['no stock for [email]', 'the cause'], array_column($m['errors'], 'message'));
        self::assertSame([1 => true], array_filter(array_map(static fn (array $error): ?bool => $error['cause'] ?? null, $m['errors'])));
        // Not also the line that Laravel logs about it.
        self::assertSame(['query', 'error'], array_column($m['timeline'], 'type'));
        self::assertSame(0, $m['timeline'][1]['ref']);

        $frames = $m['errors'][0]['frames'];
        self::assertStringEndsWith('ErrorTest.php', $frames[0]['file']);
        self::assertSame(self::class . '::{closure}', str_replace('->', '::', $frames[0]['function']));
        self::assertGreaterThan(5, count($frames));

        // The application's folder is here Testbench's.
        $errors = (new Errors(dirname(__DIR__, 3)))->read(new RuntimeException)['errors'];
        $isOwn  = array_column($errors[0]['frames'], 'in_app', 'file');
        self::assertTrue($isOwn['sdk/laravel/tests/ErrorTest.php']);
        self::assertFalse($isOwn['vendor/phpunit/phpunit/src/Framework/TestCase.php']);
    }

    public function test_the_lines_around_the_place_go_with_it(): void
    {
        $errors = new Errors(dirname(__DIR__, 3));
        $frame  = $errors->read($e = new RuntimeException('here'))['errors'][0]['frames'][0];
        $lines  = explode("\n", $frame['code']);
        self::assertStringContainsString("new RuntimeException('here')", $lines[$e->getLine() - $frame['code_from']]);
        self::assertCount(20, $lines);

        $without = (new Errors(dirname(__DIR__, 3), false))->read(new RuntimeException)['errors'][0]['frames'];
        self::assertSame([], array_column($without, 'code'));
        self::assertCount(1, array_column((new Errors(dirname(__DIR__, 3)))->read(new RuntimeException)['errors'][0]['frames'], 'code'));
    }

    public function test_lines_are_counted_as_php_counts_them(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lens') . '.php';
        try {
            file_put_contents($file, "<?php\n// مرحبا، موضوع\r\n// хорошо х\r\$text = 'موضوع';\nthrow new RuntimeException('here');\n");
            try {
                require $file;
                self::fail('nothing was thrown');
            } catch (RuntimeException $e) {
            }
            $frame = (new Errors(dirname($file)))->read($e)['errors'][0]['frames'][0];
            self::assertSame("throw new RuntimeException('here');", explode("\n", $frame['code'])[$e->getLine() - $frame['code_from']]);
            self::assertSame("\$text = 'موضوع';", explode("\n", $frame['code'])[3]);
        } finally {
            unlink($file);
            unlink(substr($file, 0, -4));
        }
    }

    public function test_an_error_the_application_caught_and_reported(): void
    {
        Route::get('/caught', static function (): string {
            $cause = new LogicException('first');
            report($cause);
            report($cause);
            report(new RuntimeException('second', 0, $cause));
            Log::error('third', ['exception' => new RuntimeException('only logged')]);

            return 'ok';
        });
        $this->get('/caught')->assertOk();
        $m = $this->message();
        self::assertSame('ok', $m['outcome']);
        self::assertSame(['first', 'second'], array_column($m['errors'], 'message'));
        self::assertSame([['error', 0], ['error', 1], ['log', null]], array_map(static fn (array $step): array => [$step['type'], $step['ref'] ?? null], $m['timeline']));
        self::assertSame('error: third', $m['timeline'][2]['text']);
    }

    public function test_a_long_chain_keeps_its_first_and_its_last(): void
    {
        $e = null;
        for ($i = 15; $i > 0; $i--) {
            $e = new RuntimeException("number {$i}", 0, $e);
        }
        Route::get('/chain', static fn (): never => throw $e);
        $this->get('/chain');
        $m    = $this->message();
        $kept = array_map(static fn (int $i): string => "number {$i}", [1, 2, 3, 4, 5, 11, 12, 13, 14, 15]);
        self::assertSame($kept, array_column($m['errors'], 'message'));
        self::assertTrue($m['details_dropped']);
        self::assertSame(0, $m['timeline'][0]['ref']);

        report(new RuntimeException('number 0', 0, $e));   // the others are known
        report(new RuntimeException('no chain'));
        self::assertSame([['number 0'], ['no chain']], array_map(static fn (array $m): array => array_column($m['errors'], 'message'), $this->messages()));
    }

    public function test_a_cause_is_not_kept_without_what_it_led_to(): void
    {
        foreach ([[1, 10], [15, 10]] as [$before, $after]) {
            Route::get("/many-{$before}", static function () use ($before, $after): string {
                for ($i = 0; $i < $before; $i++) {
                    report(new RuntimeException("before {$i}"));
                }
                report(new RuntimeException('failed', 0, new RuntimeException('why', 0, new RuntimeException('and why'))));
                for ($i = 3; $i <= $after; $i++) {
                    report(new RuntimeException("after {$i}"));
                }

                return 'ok';
            });
            $this->get("/many-{$before}");
            $m = $this->message();
            self::assertSame(array_map(static fn (int $i): string => "after {$i}", range(3, $after)), array_column($m['errors'], 'message'));
            self::assertSame([], array_filter(array_column($m['errors'], 'cause')));
            self::assertTrue($m['details_dropped']);
        }
    }

    public function test_a_message_does_not_say_where_a_class_or_function_without_a_name_is(): void
    {
        $class = (new class extends LogicException {})::class;
        report(new RuntimeException("[{$class}] is not [{$class}] {closure:/srv/a.php:5}, {closure:{closure:/srv/a.php:5}:6} or {closure}"));
        $name = 'LogicException@anonymous';
        self::assertSame("[{$name}] is not [{$name}] {closure}, {closure} or {closure}", $this->message()['errors'][0]['message']);
    }

    public function test_it_says_when_errors_are_missing(): void
    {
        $work = new Work([], 0);
        for ($i = 1; $i <= 11; $i++) {
            $work->errors([['class' => 'E', 'cause' => false]], false);
            self::assertSame($i > 10, $work->toArray()['details_dropped']);
        }
    }

    public function test_an_error_that_reports_itself(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        if (method_exists($handler, 'dontReportWhen')) {   // since Laravel 12.24
            Route::get('/caught', static function (): string {
                report($e = new ReportsItself('caught'));
                report($e);

                return 'ok';
            });
            $this->get('/caught')->assertOk();
            self::assertSame(['caught'], array_column($this->message()['errors'], 'message'));
            report(new ReportsItself('in a command'));
            self::assertSame('in a command', $this->message()['errors'][0]['message']);
        }
        Route::get('/quiet', static fn (): never => throw new class('quiet') extends ReportsItself implements ShouldntReport {});
        $this->get('/quiet')->assertStatus(500);
        self::assertArrayNotHasKey('errors', $this->message());

        Route::get('/own', static function (): never {
            throw new class('own report') extends ReportsItself {};
        });
        $this->get('/own')->assertStatus(500);
        $m = $this->message();
        self::assertSame('own report', $m['errors'][0]['message']);
        self::assertSame(ReportsItself::class . '@anonymous', $m['errors'][0]['class']);
    }

    public function test_an_error_outside_a_request(): void
    {
        report(new RuntimeException('in a command'));
        $m = $this->message();
        self::assertSame('error', $m['kind']);
        self::assertSame('in a command', $m['errors'][0]['message']);
        self::assertArrayNotHasKey('name', $m);
    }

    public function test_what_is_not_an_error(): void
    {
        Route::post('/validate', static fn () => request()->validate(['name' => 'required']));
        Route::get('/abort', static fn () => abort(403));
        $this->postJson('/validate')->assertStatus(422);
        $this->get('/abort')->assertStatus(403);
        foreach ($this->messages() as $m) {
            self::assertSame('ok', $m['outcome']);
            self::assertArrayNotHasKey('errors', $m);
        }
    }

    public function test_an_error_in_a_view_points_to_the_view(): void
    {
        $views = $this->app->basePath('resources/views');
        file_put_contents($view = $views . '/lens-broken.blade.php', "<p>\n{{ \$missing->name() }}\n</p>");
        try {
            Route::get('/view', static fn () => view('lens-broken'));
            $this->get('/view')->assertStatus(500);
        } finally {
            unlink($view);
        }
        $m = $this->message();
        self::assertStringEndsWith('ViewException', $m['errors'][0]['class']);
        $frame = $m['errors'][1]['frames'][0];
        self::assertSame(['resources/views/lens-broken.blade.php', 2, true], [$frame['file'], $frame['line'], $frame['in_app']]);
        self::assertStringNotContainsString('storage/framework', json_encode($m['errors'], JSON_UNESCAPED_SLASHES));

        // One that does not say which view it is of.
        file_put_contents($file = $this->app->storagePath('framework/views/lens-compiled.php'), '<?php return new RuntimeException;');
        $frame = (new Errors($this->app->basePath()))->read(require $file)['errors'][0]['frames'][0];
        unlink($file);
        self::assertSame(['storage/framework/views/lens-compiled.php', false], [$frame['file'], $frame['in_app']]);
    }

    public function test_a_call_that_got_no_answer(): void
    {
        Route::get('/http', static fn () => rescue(static fn () => Http::get('http://127.0.0.1:1/rates?token=x'), 'ok', false));
        $this->get('/http');
        $texts = array_column($this->message()['timeline'] ?? [], 'text');
        self::assertSame(['GET http://127.0.0.1:1/rates failed'], $texts);
    }

    public function test_the_application_is_told_of_nothing_that_goes_wrong_here(): void
    {
        // The driver's name cannot be read: every step of the recording fails.
        $connection = $this->createStub(\Illuminate\Database\Connection::class);
        $connection->method('getDriverName')->willThrowException(new RuntimeException('broken'));
        Route::get('/a', static function () use ($connection): string {
            event(new \Illuminate\Database\Events\QueryExecuted('select 1', [], 1.0, $connection));

            return 'ok';
        });
        $this->get('/a')->assertOk();
        self::assertArrayNotHasKey('errors', $this->message());
    }
}
