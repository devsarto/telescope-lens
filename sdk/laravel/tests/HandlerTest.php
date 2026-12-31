<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Lottery;
use InvalidArgumentException;
use Lens\Laravel\Recorder;
use LogicException;
use RuntimeException;
use Throwable;

/** An application with rules of its own about errors, set before the providers as in bootstrap/app.php. */
final class HandlerTest extends TestCase
{
    /** @var list<string> */
    private array $told = [];

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        $app->singleton(ExceptionHandler::class, Handler::class);
        $app->afterResolving(ExceptionHandler::class, function (Handler $handler): void {
            $handler->reportable(function (RuntimeException $e): void {
                $this->told[] = $e->getMessage();
            })->stop();
            $handler->throttleUsing(static fn (InvalidArgumentException $e) => Lottery::odds(0, 1));
            if (method_exists($handler, 'dontReportWhen')) {
                $handler->dontReportWhen(static fn ($e): bool => $e->getMessage() === 'not this one');
            }
        });
    }

    public function test_an_application_that_stops_the_report_does_not_hide_it(): void
    {
        report(new RuntimeException('stopped'));
        self::assertSame(['stopped'], $this->told);
        self::assertSame('stopped', $this->message()['errors'][0]['message']);
    }

    public function test_what_the_application_does_not_report_is_not_sent(): void
    {
        report(new InvalidArgumentException('too often'));
        if (method_exists(Handler::class, 'dontReportWhen')) {
            report(new LogicException('not this one'));
            report(new class('not this one') extends ReportsItself {});
        }
        self::assertSame([], $this->messages());
    }

    public function test_an_uncaught_error_the_application_silenced_is_not_sent(): void
    {
        if (! method_exists(Handler::class, 'dontReportWhen')) {
            self::markTestSkipped('This Laravel has no dontReportWhen().');
        }
        Route::get('/silenced', static fn (): never => throw new class('not this one') extends ReportsItself {});
        $this->get('/silenced')->assertStatus(500);
        self::assertArrayNotHasKey('errors', $this->message());
    }

    public function test_what_a_signal_handler_throws_is_not_swallowed(): void
    {
        $wasAsync = pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, static fn (): never => throw new LogicException('stop'));
        $this->expectExceptionMessage('stop');
        try {
            Recorder::safely(static fn (): bool => posix_kill(getmypid(), SIGUSR1));
        } finally {
            pcntl_signal(SIGUSR1, SIG_DFL);
            pcntl_async_signals($wasAsync);
        }
    }

    /** As before Laravel 12.24: such an error is seen only in the response, and only when that is a failure. */
    public function test_a_handler_without_a_way_to_see_errors_that_report_themselves(): void
    {
        $this->app->instance(ExceptionHandler::class, new class implements ExceptionHandler
        {
            public function report(Throwable $e): void {}

            public function shouldReport(Throwable $e): bool
            {
                return true;
            }

            public function render($request, Throwable $e): Response
            {
                return new Response('', $e->getCode());
            }

            public function renderForConsole($output, Throwable $e): void {}
        });
        Route::get('/fails/{code}', static fn (int $code): never => throw new ReportsItself('own report', $code));
        $this->get('/fails/404')->assertStatus(404);
        self::assertArrayNotHasKey('errors', $this->message());
        $this->get('/fails/500')->assertStatus(500);
        self::assertSame('own report', $this->message()['errors'][0]['message']);
    }
}
