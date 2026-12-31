<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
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
        // Not also the line that Laravel logs about it.
        self::assertSame(['query', 'error'], array_column($m['timeline'], 'type'));
        self::assertSame(0, $m['timeline'][1]['ref']);

        $frames = $m['errors'][0]['frames'];
        self::assertStringEndsWith('ErrorTest.php', $frames[0]['file']);
        self::assertSame(self::class . '::{closure}', str_replace('->', '::', $frames[0]['function']));
        self::assertGreaterThan(5, count($frames));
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

    public function test_an_error_that_reports_itself(): void
    {
        Route::get('/own', static function (): never {
            throw new class('own report') extends RuntimeException {
                public function report(): void {}
            };
        });
        $this->get('/own')->assertStatus(500);
        $m = $this->message();
        self::assertSame('own report', $m['errors'][0]['message']);
        self::assertSame('RuntimeException@anonymous', $m['errors'][0]['class']);
    }

    public function test_an_application_that_stops_the_report_does_not_hide_it(): void
    {
        $calls = 0;
        $this->app->forgetInstance(ExceptionHandler::class);
        $this->app->singleton(ExceptionHandler::class, \Illuminate\Foundation\Exceptions\Handler::class);
        $this->app->afterResolving(ExceptionHandler::class, static function ($handler) use (&$calls): void {
            $handler->reportable(static function (RuntimeException $e) use (&$calls): void {
                $calls++;
            })->stop();
        });
        report(new RuntimeException('stopped'));
        self::assertSame(1, $calls);
        self::assertSame('stopped', $this->message()['errors'][0]['message']);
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
