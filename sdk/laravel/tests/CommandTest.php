<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Lens\Laravel\Recorder;
use RuntimeException;

final class CommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app[Kernel::class]->rerouteSymfonyCommandEvents();   // Laravel does not in tests
    }

    public function test_a_command_is_one_message(): void
    {
        Artisan::command('orders:close {shop} {token} {--force} {--since=}', function (): void {
            DB::table('users')->count();
            Log::info('closing');
        });
        Artisan::call('orders:close', ['shop' => 'north', 'token' => 'abc123', '--force' => true]);
        $m = $this->message();
        self::assertSame(['command', 'orders:close', 'ok'], [$m['kind'], $m['name'], $m['outcome']]);
        self::assertSame(['shop' => 'north', 'token' => '[redacted]', '--force' => true], $m['input']);
        self::assertSame(['query', 'log'], array_column($m['timeline'], 'type'));
        self::assertSame(['exit_code' => 0], $m['facts']);
        self::assertGreaterThan(0, $m['ms']);
    }

    public function test_an_exit_code_says_that_it_failed(): void
    {
        Artisan::command('orders:close', fn (): int => 3);
        self::assertSame(3, Artisan::call('orders:close'));
        event(new Looping('database', 'default'));   // no error comes
        $m = $this->message();
        self::assertSame(['failed', ['exit_code' => 3]], [$m['outcome'], $m['facts']]);
        self::assertArrayNotHasKey('timeline', $m, 'It is not said twice.');
        self::assertArrayNotHasKey('errors', $m);
    }

    public function test_its_error_is_in_its_message(): void
    {
        Artisan::command('orders:close', fn () => throw new RuntimeException('disk is full'));
        try {
            Artisan::call('orders:close');
        } catch (RuntimeException $e) {
            report($e);   // as Laravel's kernel does when the command is its own program
        }
        $m = $this->message();
        self::assertSame(['command', 'failed', ['disk is full']], [$m['kind'], $m['outcome'], array_column($m['errors'], 'message')]);
    }

    public function test_what_it_reports_while_it_runs_is_written_at_once(): void
    {
        $messages = [];
        $read     = $this->messages(...);   // $this is the command in there
        Artisan::command('orders:watch', function () use (&$messages, $read): void {
            report(new RuntimeException('no paper'));
            $messages = $read();
        });
        Artisan::call('orders:watch');
        self::assertSame(['error', ['no paper']], [$messages[0]['kind'] ?? null, array_column($messages[0]['errors'] ?? [], 'message')]);
        $m = $this->message();
        self::assertSame(['command', 'ok', $messages[0]['trace']], [$m['kind'], $m['outcome'], $m['trace']]);
        self::assertArrayNotHasKey('errors', $m);
    }

    public function test_a_command_in_a_request_and_one_that_calls_another(): void
    {
        Artisan::command('inner', fn () => DB::table('users')->find(1));
        Artisan::command('outer', function (): void {
            DB::table('users')->count();
            $this->call('inner');   // a part of this one: Laravel tells nothing about it
        });
        Route::get('/close', static function (): string {
            Artisan::call('outer');
            DB::table('users')->max('id');

            return 'ok';
        });
        $this->get('/close')->assertOk();
        [$command, $request] = $this->messages();
        self::assertSame('outer', $command['name']);
        self::assertCount(2, $command['queries']);
        self::assertSame(['command', 'query'], array_column($request['timeline'], 'type'));
        self::assertSame($request['trace'], $command['trace']);
    }

    public function test_commands_that_are_not_recorded(): void
    {
        Artisan::command('ignored:this', fn () => report(new RuntimeException('still sent')));
        Artisan::call('list');
        Artisan::call('schedule:run');
        Artisan::call('vendor:publish', ['--tag' => 'laravel-assets']);   // Composer runs it, in a new application too
        Artisan::call('ignored:this');
        self::assertSame('error', $this->message()['kind']);
    }

    public function test_the_trace_comes_from_the_scheduler_that_started_this_program(): void
    {
        Artisan::command('orders:close', fn () => null);
        putenv(Recorder::TRACE . '=4bf92f3577b34da6a3ce929d0e0e4736');
        try {
            Artisan::call('orders:close');
        } finally {
            putenv(Recorder::TRACE);
        }
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $this->message()['trace']);
    }
}
