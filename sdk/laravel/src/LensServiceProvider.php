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
use Throwable;

final class LensServiceProvider extends ServiceProvider
{
    /** Not in boot(): this way an error in the boot of another provider is seen too. */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/lens.php', 'lens');
        $config = $this->app['config']['lens'];
        if (! $config['enabled']) {
            return;
        }

        $recorder = new Recorder(new Inbox($config['inbox']), new Errors($this->app->basePath()), $config['ignore_paths']);
        $this->app->instance(Recorder::class, $recorder);
        $this->listen($recorder);
        $this->callAfterResolving(Kernel::class, static function (object $kernel): void {
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(RecordRequest::class);
            }
        });

        if ($this->app->runningInConsole() || isset($_SERVER['LARAVEL_OCTANE'])) {
            // One process, many requests. Last, so that what others do after the response is seen.
            $this->app->booted(fn () => $this->app->terminating(static fn () => Recorder::safely($recorder->flush(...))));
        } else {
            // One process, one request. This also runs after exit(), dd() and a fatal error, when Laravel's terminate does not.
            $recorder->open();
            register_shutdown_function(static fn () => Recorder::safely($recorder->shutdown(...)));
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/lens.php' => $this->app->configPath('lens.php')], 'lens-config');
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

        $report = static function (object $handler) use ($recorder): void {
            if (method_exists($handler, 'reportable')) {
                $handler->reportable(static function (Throwable $e) use ($recorder): void {
                    Recorder::safely(static fn () => $recorder->error($e));
                });
            }
        };
        // "resolving" comes before the application's own callbacks, which can stop the ones after them.
        $this->app->resolved(ExceptionHandler::class)
            ? $report($this->app->make(ExceptionHandler::class))
            : $this->app->resolving(ExceptionHandler::class, $report);
    }
}
