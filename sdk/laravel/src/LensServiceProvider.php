<?php

namespace Lens\Laravel;

use Closure;
use Illuminate\Auth\Access\Events\GateEvaluated;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Queue;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Lens\Commit;
use Lens\Inbox;
use Lens\Laravel\Browser\CorrectPage;
use Lens\Laravel\Browser\Page;
use Lens\Laravel\Browser\Script;
use Lens\Laravel\Browser\Settings;
use Lens\Laravel\Console\BrowserCommand;
use Lens\Laravel\Console\InstallCommand;
use Lens\Laravel\Console\McpCommand;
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
                // Not kept in the configuration: config:cache would keep the commit of today for the next deploy.
                $version = ['release' => $config['release'] ?? null, 'commit' => Commit::of($this->app->basePath())];
                // The setting first: when it is off, a request does not even load the class.
                if (($config['browser'] ?? false) && Settings::current()->isOn()) {
                    $config['ignore_paths'] = [...(array) $config['ignore_paths'], Settings::PATH . '/*'];
                    $this->takeFromBrowsers($version);   // first: RecordRequest must be outside of its middleware
                }
                $this->record(new Recorder(new Inbox($config['inbox']), new Errors($this->app->basePath(), (bool) ($config['code'] ?? true)), $version,
                    array_map('strtolower', (array) ($config['log_levels'] ?? [])), new More((array) ($config['send'] ?? []))), $config);
            }
        });
    }

    public function boot(): void
    {
        // Also when Lens is off: a view that has them shows nothing then.
        $this->callAfterResolving('blade.compiler', static function (BladeCompiler $blade): void {
            $blade->directive('lensBrowser', static fn (): string => '<?php echo \\' . Page::class . '::data(); ?>');
            $blade->directive('lensBrowserScript', static fn (string $nonce): string => '<?php echo \\' . Page::class . "::script({$nonce}); ?>");
        });
        if ($this->app->bound(Page::class) && ! $this->app->routesAreCached()) {
            Recorder::safely(Script::routes(...));
        }
        if ($this->app->runningInConsole()) {
            $this->commands([BrowserCommand::class, InstallCommand::class, McpCommand::class, StartCommand::class, UserCommand::class]);
            $this->publishes([self::CONFIG => $this->app->configPath('lens.php')], 'lens-config');
        }
    }

    /** A configuration that was cached before this package was installed has none of these. */
    private function settings(): array
    {
        $config = array_filter((array) $this->app['config']['lens'], static fn (mixed $value): bool => $value !== null);

        return isset($config['enabled'], $config['inbox'], $config['ignore_paths'], $config['ignore_jobs'], $config['ignore_commands']) ? $config : $config + require self::CONFIG;
    }

    /** @param array{release: ?string, commit: ?string} $version */
    private function takeFromBrowsers(array $version): void
    {
        $this->app->singleton(Page::class, fn (): Page => new Page(Settings::current(), $this->app->make(Requests::class), $version));
        $this->callAfterResolving(Kernel::class, static function (object $kernel): void {
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(CorrectPage::class);
            }
        });
    }

    private function record(Recorder $recorder, array $config): void
    {
        $requests = new Requests($recorder, (array) $config['ignore_paths'], (bool) ($config['count_guests'] ?? true));
        $this->app->instance(Requests::class, $requests);
        // These are made when the first of their events comes: most requests have none.
        $this->app->singleton(Jobs::class, static fn (): Jobs => new Jobs($recorder, (array) $config['ignore_jobs']));
        $this->app->singleton(Commands::class, static fn (): Commands => new Commands($recorder, (array) $config['ignore_commands']));
        $this->app->singleton(Crons::class, static fn (): Crons => new Crons($recorder, (array) $config['ignore_commands']));
        $this->app->singleton(Mails::class, static fn (): Mails => new Mails($recorder));
        $this->app->singleton(Notifications::class, static fn (): Notifications => new Notifications($recorder));
        $this->listen($recorder, (bool) ($config['cache_keys'] ?? true));
        $this->callAfterResolving(Kernel::class, static function (object $kernel): void {
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(RecordRequest::class);
            }
        });

        if ($this->app->runningInConsole() || isset($_SERVER['LARAVEL_OCTANE'])) {
            // One process, many requests. Last, so that what others do after the response is seen: a job that is
            // dispatched after the response is added to this list during the request, so this adds itself behind it.
            $flush = static fn () => Recorder::safely($requests->flush(...));
            $this->app->booted(fn () => $this->app->terminating(static fn () => app()->terminating($flush)));
            register_shutdown_function(static fn () => Recorder::safely($recorder->stop(...)));
        } else {
            // One process, one request, and this begins at once. It also ends after exit(), dd() and a fatal error, when
            // Laravel's terminate does not run.
            $requests->open();
            register_shutdown_function(static function () use ($recorder, $requests): void {
                Recorder::safely($recorder->stop(...));
                Recorder::safely($requests->shutdown(...));
            });
        }
    }

    private function listen(Recorder $recorder, bool $keepsCacheKeys): void
    {
        // Nothing is returned: false would keep the event from the application's own listeners, and stop a worker.
        $on = function (string|array $event, Closure $do): void {
            $this->app['events']->listen($event, static function (object $event) use ($do): void {
                Recorder::safely(static fn () => $do($event));
            });
        };
        $on(QueryExecuted::class, $recorder->query(...));
        $on(MessageLogged::class, $recorder->log(...));
        $on([ResponseReceived::class, ConnectionFailed::class], $recorder->http(...));

        $on(MessageSending::class, static fn () => app(Mails::class)->start());
        $on(MessageSent::class, static fn (MessageSent $event) => app(Mails::class)->finish($event));
        $on(NotificationSending::class, static fn (NotificationSending $event) => app(Notifications::class)->start($event));
        $on([NotificationSent::class, NotificationFailed::class], static fn (object $event) => app(Notifications::class)->finish($event));
        $cache = new CacheUse($recorder, $keepsCacheKeys);
        foreach (array_keys(CacheUse::FACTS) as $event) {
            $this->app['events']->listen($event, $cache->counter($event));
        }

        $events = new Events($recorder);
        $this->app['events']->listen('*', static function (string $name, array $payload) use ($events): void {
            $events->seen($name, $payload);
        });
        $on(GateEvaluated::class, (new Gates($recorder))->evaluated(...));
        $on(CommandExecuted::class, (new RedisUse($recorder, $keepsCacheKeys))->executed(...));
        $this->callAfterResolving('redis', static function (object $redis): void {
            if (method_exists($redis, 'enableEvents')) {
                $redis->enableEvents();   // Laravel tells of no command without it
            }
        });

        $on(JobProcessing::class, static fn (JobProcessing $event) => app(Jobs::class)->start($event));
        $on(JobFailed::class, static fn (JobFailed $event) => app(Jobs::class)->failed($event));
        $on([JobProcessed::class, JobExceptionOccurred::class, JobAttempted::class], static fn (object $event) => app(Jobs::class)->finish($event));
        $on(JobTimedOut::class, static fn (JobTimedOut $event) => app(Jobs::class)->timeout($event));
        $on(Looping::class, $recorder->settle(...));   // a worker, before it asks for the next job
        $this->callAfterResolving('queue', static fn () => Queue::createPayloadUsing(static function (mixed $connection = null, mixed $queue = null, mixed $payload = []): array {
            $stamp = [];
            Recorder::safely(static function () use (&$stamp, $connection, $queue, $payload): void {
                $stamp = app(Jobs::class)->stamp((array) $payload, (string) $connection, (string) $queue);
            });

            return $stamp;
        }));

        $on(CommandStarting::class, static fn (CommandStarting $event) => app(Commands::class)->start($event));
        $on(CommandFinished::class, static fn (CommandFinished $event) => app(Commands::class)->finish($event));

        $on(ScheduledTaskStarting::class, static fn (ScheduledTaskStarting $event) => app(Crons::class)->start($event));
        $on([ScheduledTaskFinished::class, ScheduledTaskFailed::class], static fn (object $event) => app(Crons::class)->finish($event));
        $on(ScheduledTaskSkipped::class, static fn (ScheduledTaskSkipped $event) => app(Crons::class)->skip($event));
        $on(ScheduledBackgroundTaskFinished::class, static fn (ScheduledBackgroundTaskFinished $event) => app(Crons::class)->finishInBackground($event));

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
