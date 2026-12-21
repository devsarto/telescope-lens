<?php

namespace DevSarto\TelescopeLens\Services\Issues\Capture;

use DevSarto\TelescopeLens\Support\LensLog;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\Looping;
use Throwable;

/**
 * Connects the collector, the scope and the capturer to the framework.
 *
 * Every listener here runs inside the application's own request, so each one
 * does as little as it can and is wrapped: a failure in monitoring is never
 * allowed to become a failure of the application.
 */
class CaptureRegistrar
{
    private static bool $shutdownRegistered = false;

    public function __construct(private readonly Application $app) {}

    public function register(): void
    {
        if (\DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder::enabled()) {
            $this->performance();
        }

        if (\DevSarto\TelescopeLens\Services\Performance\CronMonitor::enabled() && $this->app->runningInConsole()) {
            $this->cron();
        }

        if (! config('telescope-lens.issues.enabled', true) || ! config('telescope-lens.issues.capture', true)) {
            return;
        }

        $this->exceptions();
        $this->lifecycle();
        $this->breadcrumbs();
        $this->shutdown();
    }

    /** Fatal errors, exhausted memory, time-limit kills — and scripts that end with `exit`. */
    private function shutdown(): void
    {
        if (config('telescope-lens.fatal.capture', true) && config('telescope-lens.spool.enabled', true)) {
            $this->quietly(fn () => (new ShutdownCapture(
                $this->app->make(\DevSarto\TelescopeLens\Services\Transport\Spool::class),
                $this->app->make(Scope::class),
                $this->app->make(\DevSarto\TelescopeLens\Services\Privacy\Redactor::class),
                [
                    'app'         => '',
                    'environment' => mb_substr((string) $this->app->environment(), 0, 50),
                    // Asked only if a fatal error happens: resolving it can read .git, which is
                    // not something to do on every request.
                    'release'     => $this->app->make(\DevSarto\TelescopeLens\Services\ReleaseResolver::class),
                    'hostname'    => gethostname() ?: null,
                    'base'        => str_replace('\\', '/', $this->app->basePath()),
                    'laravel'     => implode('.', array_slice(explode('.', $this->app->version()), 0, 2)),
                    'scrub'       => EventFilter::scrubbing(),
                    'local'       => \DevSarto\TelescopeLens\TelescopeLens::mode() !== 'agent',
                    'forward'     => \DevSarto\TelescopeLens\Services\Transport\DeferredTransport::forwarding(),
                ],
                (int) config('telescope-lens.fatal.reserved_kb', 256),
            ))->register());
        }

        // A script that ends with exit() or dd() never reaches the framework's terminate step.
        // One function for the whole process, looking up whichever application is current.
        if (! static::$shutdownRegistered) {
            static::$shutdownRegistered = true;

            register_shutdown_function(static function () {
                try {
                    $app = \Illuminate\Container\Container::getInstance();

                    // After a fatal error there is no memory or time for this; that case has its own handler.
                    if (! ShutdownCapture::fatalSeen() && $app->bound(Capturer::class) && $app->resolved(ExceptionCollector::class)
                        && $app->make(ExceptionCollector::class)->hasPending()) {
                        $app->make(Capturer::class)->flush();
                    }
                } catch (Throwable) {
                }
            });
        }
    }

    private function exceptions(): void
    {
        $hook = function ($handler) {
            if (! is_object($handler) || ! method_exists($handler, 'reportable')) {
                return;
            }

            // Returns nothing: a `false` here would stop the application's own reporting.
            $handler->reportable(function (Throwable $e) {
                $this->quietly(fn () => $this->app->make(ExceptionCollector::class)->capture($e));
            });

            if (method_exists($handler, 'renderable')) {
                $handler->renderable(function (Throwable $e) {
                    $this->quietly(fn () => $this->app->make(ExceptionCollector::class)->markUnhandled($e));

                    return null;   // not a response: rendering carries on as usual
                });
            }
        };

        if ($this->app->resolved(ExceptionHandler::class)) {
            $hook($this->app->make(ExceptionHandler::class));
        } else {
            $this->app->afterResolving(ExceptionHandler::class, $hook);
        }
    }

    private function lifecycle(): void
    {
        $events = $this->app['events'];

        // The response of a request whose exception nobody caught carries that exception.
        $events->listen(RequestHandled::class, fn ($event) => $this->quietly(function () use ($event) {
            $this->app->make(Scope::class)->runtime(['status' => (string) $event->response->getStatusCode()]);

            if (($event->response->exception ?? null) instanceof Throwable) {
                $this->app->make(ExceptionCollector::class)->markUnhandled($event->response->exception);
            }
        }));

        $events->listen(CommandStarting::class, fn ($event) => $this->quietly(
            fn () => $this->app->make(Scope::class)->runtime(['command' => (string) $event->command])
        ));

        // Queue workers: one scope per job. A `sync` job runs inside a request and shares its scope.
        $events->listen(JobProcessing::class, fn ($event) => $this->quietly(function () use ($event) {
            if ($event->connectionName === 'sync') {
                return;
            }
            $this->app->make(Capturer::class)->flush();
            $this->app->make(Scope::class)->runtime([
                'job'   => method_exists($event->job, 'resolveName') ? $event->job->resolveName() : null,
                'queue' => method_exists($event->job, 'getQueue') ? $event->job->getQueue() : null,
            ]);
        }));

        $failed = fn ($event) => $this->quietly(function () use ($event) {
            if (($event->exception ?? null) instanceof Throwable) {
                $this->app->make(ExceptionCollector::class)->markUnhandled($event->exception);
            }
        });
        $events->listen(JobExceptionOccurred::class, $failed);
        $events->listen(JobFailed::class, $failed);

        // Registered once the application has booted, so these run after Telescope's own
        // listeners for the same moments: Telescope stores first and its entries link the
        // issue to a batch; whatever it did not deliver is recorded here.
        $this->app->booted(function () use ($events) {
            $flush = fn () => $this->quietly(fn () => $this->app->make(Capturer::class)->flush());

            $this->app->terminating($flush);

            $afterJob = fn ($event) => $event->connectionName === 'sync' ? null : $flush();
            $events->listen(JobProcessed::class, $afterJob);
            $events->listen(JobFailed::class, $afterJob);
            // A job that will be retried ends with neither of the two above.
            $events->listen(Looping::class, $flush);
        });
    }

    private function breadcrumbs(): void
    {
        $events = $this->app['events'];
        $logs   = array_map('strtolower', (array) config('telescope-lens.issues.log_levels', []));
        $trail  = (bool) config('telescope-lens.issues.breadcrumbs.enabled', true);

        $events->listen(MessageLogged::class, fn ($event) => $this->quietly(function () use ($event, $logs, $trail) {
            // The package's own warnings, and exceptions (those arrive through the handler).
            $message = (string) $event->message;
            if (LensLog::isOwn($message, (array) $event->context) || ($event->context['exception'] ?? null) instanceof Throwable) {
                return;
            }

            if (in_array(strtolower((string) $event->level), $logs, true)) {
                $context = array_filter((array) $event->context, fn ($v) => is_scalar($v) || is_array($v) || $v === null);
                $this->app->make(ExceptionCollector::class)->captureLog((string) $event->level, $message, $context);
            }

            if ($trail) {
                $this->app->make(Scope::class)->breadcrumb('log', $message, ['level' => (string) $event->level]);
            }
        }));

        if (! $trail) {
            return;
        }

        $events->listen(QueryExecuted::class, fn ($event) => $this->quietly(function () use ($event) {
            // The statement without its values, and never the package's or Telescope's own.
            if (str_contains($event->sql, 'telescope_')) {
                return;
            }
            $this->app->make(Scope::class)->breadcrumb('query', $event->sql, [
                'ms'         => round((float) $event->time, 1),
                'connection' => $event->connectionName,
            ]);
        }));

        $events->listen(ResponseReceived::class, fn ($event) => $this->quietly(function () use ($event) {
            $this->app->make(Scope::class)->breadcrumb('http', $event->request->method() . ' ' . $this->withoutQuery($event->request->url()), [
                'status' => $event->response->status(),
            ]);
        }));

        $events->listen(ConnectionFailed::class, fn ($event) => $this->quietly(function () use ($event) {
            $this->app->make(Scope::class)->breadcrumb('http', $event->request->method() . ' ' . $this->withoutQuery($event->request->url()), [
                'status' => 'connection failed',
            ]);
        }));

        $events->listen(JobQueued::class, fn ($event) => $this->quietly(function () use ($event) {
            $job = $event->job;
            $this->app->make(Scope::class)->breadcrumb('job', 'Queued ' . (is_object($job) ? get_class($job) : (string) $job), [
                'connection' => $event->connectionName,
            ]);
        }));
    }

    private function cron(): void
    {
        $events  = $this->app['events'];
        $monitor = fn () => $this->app->make(\DevSarto\TelescopeLens\Services\Performance\CronMonitor::class);

        // Laravel emits Finished followed by Failed for a non-zero foreground exit.
        $recorded = new \WeakMap();
        $events->listen(\Illuminate\Console\Events\ScheduledTaskStarting::class, function ($e) use ($monitor, $recorded) {
            unset($recorded[$e->task]);
            $this->quietly(fn () => $monitor()->starting($e->task));
        });
        $events->listen(\Illuminate\Console\Events\ScheduledTaskFinished::class, function ($e) use ($monitor, $recorded) {
            if (! $e->task->runInBackground) {
                $this->quietly(function () use ($monitor, $recorded, $e) {
                    $monitor()->finished($e->task, (float) $e->runtime);
                    if ($e->task->exitCode != 0) {
                        $recorded[$e->task] = true;
                    }
                });
            }
        });
        $events->listen(\Illuminate\Console\Events\ScheduledBackgroundTaskFinished::class, fn ($e) => $this->quietly(
            fn () => $monitor()->backgroundFinished($e->task)
        ));
        $events->listen(\Illuminate\Console\Events\ScheduledTaskFailed::class, function ($e) use ($monitor, $recorded) {
            if (isset($recorded[$e->task])) {
                unset($recorded[$e->task]);
                return;
            }
            $this->quietly(fn () => $monitor()->executionFailed($e->task, get_class($e->exception) . ': ' . $e->exception->getMessage()));
        });
        $events->listen(\Illuminate\Console\Events\ScheduledTaskSkipped::class, fn ($e) => $this->quietly(fn () => $monitor()->skipped($e->task)));
    }

    private function performance(): void
    {
        $events   = $this->app['events'];
        $recorder = fn () => $this->app->make(\DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder::class);

        // So a route's numbers on the Performance tab lead to the requests behind them.
        \DevSarto\TelescopeLens\Services\Performance\RouteTag::register();
        // And a host's numbers on Outbound HTTP lead to its calls.
        \DevSarto\TelescopeLens\Services\Performance\HostTag::register();
        // And a query pattern on Queries leads to its statements.
        \DevSarto\TelescopeLens\Services\Performance\QueryFamily::register();

        $events->listen(QueryExecuted::class, fn ($event) => $this->quietly(
            fn () => $recorder()->query($event->sql, (float) $event->time, $event->connectionName)
        ));

        $events->listen(RequestHandled::class, fn ($event) => $this->quietly(function () use ($event, $recorder) {
            $route = $event->request->route();
            $start = $event->request->server('REQUEST_TIME_FLOAT') ?: (defined('LARAVEL_START') ? LARAVEL_START : null);

            // The dashboard and Telescope itself are not the application.
            $own = array_filter([trim((string) config('telescope-lens.route.prefix', 'telescope-lens'), '/'), trim((string) config('telescope.path', 'telescope'), '/')]);
            foreach ($own as $prefix) {
                if ($event->request->is($prefix, $prefix . '/*')) {
                    $recorder()->reset();

                    return;
                }
            }

            $recorder()->responded(
                $event->response->getStatusCode(),
                $event->request->method(),
                $route ? '/' . ltrim((string) $route->uri(), '/') : null,
                $start ? (float) $start : null,
            );
        }));

        // Outgoing HTTP calls, per host: the Outbound HTTP page.
        $events->listen(ResponseReceived::class, fn ($event) => $this->quietly(function () use ($event, $recorder) {
            $time = $event->response->transferStats?->getTransferTime();
            $recorder()->http(\DevSarto\TelescopeLens\Services\Performance\HostTag::hostOf($event->request->url()), $event->response->status(), $time !== null ? $time * 1000 : null);
        }));
        $events->listen(ConnectionFailed::class, fn ($event) => $this->quietly(
            fn () => $recorder()->http(\DevSarto\TelescopeLens\Services\Performance\HostTag::hostOf($event->request->url()), null, null)
        ));

        // A worker's jobs are not requests: each starts clean, so memory stays flat, and writes
        // its queries and HTTP calls when it ends. A job on the sync queue runs inside whoever
        // dispatched it (often a web request) and is part of its work.
        $events->listen(JobProcessing::class, fn ($event) => $event->connectionName === 'sync' ? null
            : $this->quietly(fn () => $recorder()->jobStarted((string) $event->connectionName)));
        $ended = fn ($event) => $event->connectionName === 'sync' ? null
            : $this->quietly(fn () => $recorder()->flushWork());
        $events->listen(JobProcessed::class, $ended);
        $events->listen(JobFailed::class, $ended);
        $events->listen(\Illuminate\Queue\Events\JobReleasedAfterException::class, $ended);

        // Before the issue flush, which clears the breadcrumbs these issues carry.
        $this->app->booted(fn () => $this->app->terminating(fn () => $this->quietly(fn () => $recorder()->flush())));
    }

    /** Query strings carry tokens and personal data; the path says enough. */
    private function withoutQuery(string $url): string
    {
        return (string) strtok($url, '?');
    }

    private function quietly(\Closure $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
            // Monitoring must never break the application.
        }
    }
}
