<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\Lottery;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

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
}
