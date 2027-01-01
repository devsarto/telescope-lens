<?php

namespace Lens\Laravel;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\ServiceProvider;
use Lens\Inbox;
use Lens\Laravel\Console\InstallCommand;
use Lens\Laravel\Console\StartCommand;
use Lens\Laravel\Console\UserCommand;
use Throwable;

final class LensServiceProvider extends ServiceProvider
{
    private const CONFIG = __DIR__ . '/../config/lens.php';

    /** Not in boot(): this way an error in the boot of another provider is seen too. */
    public function register(): void
    {
        // Also when it goes wrong, the application starts, and `artisan config:clear` can put it right.
        Recorder::safely(function (): void {
            $this->mergeConfigFrom(self::CONFIG, 'lens');
            $config = $this->settings();
            $this->app['config']->set('lens', $config);   // the commands need the same ones
            if ($config['enabled']) {
                $this->record(new Recorder(new Inbox($config['inbox']), new Errors($this->app->basePath())), (array) $config['ignore_paths']);
            }
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, StartCommand::class, UserCommand::class]);
            $this->publishes([self::CONFIG => $this->app->configPath('lens.php')], 'lens-config');
        }
    }

    /** A configuration that was cached before this package was installed has none of these. */
    private function settings(): array
    {
        $config = array_filter((array) $this->app['config']['lens'], static fn (mixed $value): bool => $value !== null);

        return isset($config['enabled'], $config['inbox'], $config['ignore_paths']) ? $config : $config + require self::CONFIG;
    }

    /** @param list<string> $ignorePaths */
    private function record(Recorder $recorder, array $ignorePaths): void
    {
        $requests = new Requests($recorder, $ignorePaths);
        $this->app->instance(Requests::class, $requests);
        $this->listen($recorder);
        $this->callAfterResolving(Kernel::class, static function (object $kernel): void {
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(RecordRequest::class);
            }
        });

        if ($this->app->runningInConsole() || isset($_SERVER['LARAVEL_OCTANE'])) {
            // One process, many requests. Last, so that what others do after the response is seen.
            $this->app->booted(fn () => $this->app->terminating(static fn () => Recorder::safely($requests->flush(...))));
        } else {
            // One process, one request. Providers run queries before it is known, so this begins at once. It also
            // ends after exit(), dd() and a fatal error, when Laravel's terminate does not run.
            $recorder->begin();
            register_shutdown_function(static fn () => Recorder::safely($requests->shutdown(...)));
        }
    }

    private function listen(Recorder $recorder): void
    {
        // No listener returns a value: false would keep the event from the application's own listeners.
        $events = $this->app['events'];
        $events->listen(QueryExecuted::class, static function (QueryExecuted $event) use ($recorder): void {
            Recorder::safely(static fn () => $recorder->query($event));
        });
        $events->listen(MessageLogged::class, static function (MessageLogged $event) use ($recorder): void {
            Recorder::safely(static fn () => $recorder->log($event));
        });
        $events->listen([ResponseReceived::class, ConnectionFailed::class], static function (ResponseReceived|ConnectionFailed $event) use ($recorder): void {
            Recorder::safely(static fn () => $recorder->http($event));
        });

        $error = static function (Throwable $e) use ($recorder): void {
            Recorder::safely(static fn () => $recorder->error($e));
        };
        $report = static function (object $handler) use ($error): void {
            if (method_exists($handler, 'reportable')) {
                $handler->reportable($error);
            }
        };
        // An exception with a report() method reports itself, and Laravel tells nobody else. This question is asked
        // just before. Laravel has it since 12.24.
        $ownReport = static function (object $handler) use ($error): void {
            if (method_exists($handler, 'dontReportWhen')) {
                $handler->dontReportWhen(static function (Throwable $e) use ($error): bool {
                    if (method_exists($e, 'report')) {
                        $error($e);
                    }

                    return false;
                });
            }
        };
        if ($this->app->resolved(ExceptionHandler::class)) {
            $report($this->app->make(ExceptionHandler::class));
            $ownReport($this->app->make(ExceptionHandler::class));
        } else {
            // Before the application's own callbacks, which can stop the ones after them,
            $this->app->resolving(ExceptionHandler::class, $report);
            // and after them, because it must not see what the application does not report.
            $this->app->afterResolving(ExceptionHandler::class, $ownReport);
        }
    }
}
