<?php

namespace DevSarto\TelescopeLens;

use DevSarto\TelescopeLens\Support\LensLog;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use DevSarto\TelescopeLens\Commands\InstallCommand;
use DevSarto\TelescopeLens\Commands\McpServerCommand;
use DevSarto\TelescopeLens\Commands\PruneCommand;
use DevSarto\TelescopeLens\Commands\StatusCommand;
use DevSarto\TelescopeLens\Commands\ConfigureCommand;
use DevSarto\TelescopeLens\Commands\SyncEntriesCommand;
use DevSarto\TelescopeLens\Contracts\EmbedderContract;
use DevSarto\TelescopeLens\Contracts\LLMProvider;
use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Listeners\TelescopeListener;
use DevSarto\TelescopeLens\Services\Embedder;
use DevSarto\TelescopeLens\Services\Alerts\AlertDispatcher;
use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use DevSarto\TelescopeLens\Services\Issues\Capture\Capturer;
use DevSarto\TelescopeLens\Services\Issues\Capture\CaptureRegistrar;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventBuilder;
use DevSarto\TelescopeLens\Services\Issues\Capture\EventFilter;
use DevSarto\TelescopeLens\Services\Issues\Capture\ExceptionCollector;
use DevSarto\TelescopeLens\Services\Issues\Capture\Scope;
use DevSarto\TelescopeLens\Services\Transport\DeferredTransport;
use DevSarto\TelescopeLens\Services\Transport\EventTransport;
use DevSarto\TelescopeLens\Services\Transport\HttpTransport;
use DevSarto\TelescopeLens\Services\Transport\LocalTransport;
use DevSarto\TelescopeLens\Services\Transport\Spool;
use DevSarto\TelescopeLens\Services\Transport\SpoolFlusher;
use DevSarto\TelescopeLens\Services\Timing\EntryDurations;
use DevSarto\TelescopeLens\Services\Tracing\JobTracer;
use DevSarto\TelescopeLens\Services\Issues\IssueFingerprinter;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\ReleaseResolver;
use DevSarto\TelescopeLens\Services\FilterBuilder;
use DevSarto\TelescopeLens\Services\BatchViewService;
use DevSarto\TelescopeLens\Services\SourceMapResolver;
use DevSarto\TelescopeLens\Services\LLMAdapter;
use DevSarto\TelescopeLens\Services\PgvectorService;
use DevSarto\TelescopeLens\Services\QdrantService;
use DevSarto\TelescopeLens\Services\QueryProcessorService;

class TelescopeLensServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/telescope-lens.php', 'telescope-lens'
        );

        \DevSarto\TelescopeLens\Services\TelemetryStorage::configure(config('telescope-lens.storage_connection'));

        // In register(), so these listeners run before the storage listeners Telescope adds in boot().
        if (class_exists(\Laravel\Telescope\Telescope::class)) {
            $this->app->singleton(EntryDurations::class);
            $this->app->make(EntryDurations::class)->register($this->app['events']);
            $this->app->singleton(JobTracer::class);
            $this->app->make(JobTracer::class)->register($this->app['events']);
        }

        $this->app->singleton(VectorStore::class, function ($app) {
            $driver = config('telescope-lens.vector_store.driver', 'qdrant');

            if ($driver === 'pgvector') {
                // Same resolution as the migration: explicit connection, else Telescope's.
                return new PgvectorService(
                    config('telescope-lens.pgvector.connection')
                        ?: config('telescope.storage.database.connection')
                );
            }

            $url    = parse_url(config('telescope-lens.qdrant.url', 'http://localhost:6333'));
            $host   = $url['host'] ?? 'localhost';
            $port   = $url['port'] ?? 6333;
            $apiKey = config('telescope-lens.qdrant.api_key');
            return new QdrantService($host, $port, $apiKey ?: null);
        });

        $this->app->singleton(Embedder::class, fn () => new Embedder(
            config('telescope-lens.embedding.provider', 'auto')
        ));

        $this->app->alias(Embedder::class, EmbedderContract::class);

        $this->app->singleton(LLMAdapter::class, fn () => new LLMAdapter(
            config('telescope-lens.llm.driver', 'ollama')
        ));

        $this->app->alias(LLMAdapter::class, LLMProvider::class);

        $this->app->singleton(QueryProcessorService::class, fn ($app) =>
            new QueryProcessorService($app->make(LLMAdapter::class))
        );

        $this->app->singleton(FilterBuilder::class);
        $this->app->singleton(BatchViewService::class);
        $this->app->singleton(SourceMapResolver::class);

        $this->app->singleton(ReleaseResolver::class);
        $this->app->singleton(IssueFingerprinter::class);
        $this->app->singleton(AlertDispatcher::class);
        $this->app->singleton(AlertSender::class);
        $this->app->singleton(IssueRecorder::class);

        $this->app->singleton(Scope::class);
        $this->app->singleton(ExceptionCollector::class);
        $this->app->singleton(EventBuilder::class);
        $this->app->singleton(EventFilter::class);
        $this->app->singleton(Capturer::class);
        $this->app->singleton(Spool::class, fn () => Spool::fromConfig());
        $this->app->singleton(SpoolFlusher::class);
        $this->app->singleton(HttpTransport::class);
        $this->app->singleton(LocalTransport::class);
        // An agent sends its events to the monitor; everything else records them here.
        $this->app->singleton(EventTransport::class, fn ($app) => $app->make(
            DeferredTransport::enabled() ? DeferredTransport::class
                : (TelescopeLens::mode() === 'agent' ? HttpTransport::class : LocalTransport::class)
        ));
        $this->app->singleton(\DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder::class);
        $this->app->singleton(\DevSarto\TelescopeLens\Services\Monitor\AppRegistry::class);
        $this->app->singleton(\DevSarto\TelescopeLens\Services\Monitor\AppMonitor::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'telescope-lens');

        \DevSarto\TelescopeLens\Services\Browser\RequestId::register();
        \Illuminate\Support\Facades\Blade::directive('lensErrors', fn (string $nonce = '') =>
            "<?php echo app(\\DevSarto\\TelescopeLens\\Services\\Browser\\BrowserSdk::class)->render(request(), " . ($nonce !== '' ? $nonce : 'null') . "); ?>");
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // The package's migrations are dated 2024; Telescope's is published with the date it
        // was installed. When both run together, ours come first and `telescope_entries`
        // is not there yet — so the column it needs is added once the run has finished.
        if ($this->app->runningInConsole()) {
            $this->app['events']->listen(
                \Illuminate\Database\Events\MigrationsEnded::class,
                function ($event) {
                    if (($event->method ?? 'up') === 'up') {
                        static::ensureSearchTextColumn();
                    }
                }
            );
        }

        $this->registerGate();
        $this->registerTelescopeListener();
        (new CaptureRegistrar($this->app))->register();
        $this->registerSchedule();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/telescope-lens.php' => config_path('telescope-lens.php'),
            ], 'telescope-lens-config');

            $this->publishes([
                __DIR__ . '/../database/migrations' => database_path('migrations'),
            ], 'telescope-lens-migrations');

            $this->publishes([
                __DIR__ . '/../resources/views/telescope/layout.blade.php' => resource_path('views/vendor/telescope/layout.blade.php'),
            ], 'telescope-lens-telescope-views');

            $this->commands([
                InstallCommand::class,
                McpServerCommand::class,
                \DevSarto\TelescopeLens\Commands\McpInstallCommand::class,
                SyncEntriesCommand::class,
                PruneCommand::class,
                StatusCommand::class,
                ConfigureCommand::class,
                \DevSarto\TelescopeLens\Commands\IssuesCommand::class,
                \DevSarto\TelescopeLens\Commands\IssuesBackfillCommand::class,
                \DevSarto\TelescopeLens\Commands\IssuesPruneCommand::class,
                \DevSarto\TelescopeLens\Commands\IssuesTestCommand::class,
                \DevSarto\TelescopeLens\Commands\AlertsTestCommand::class,
                \DevSarto\TelescopeLens\Commands\ReleaseCommand::class,
                \DevSarto\TelescopeLens\Commands\AlertsDigestCommand::class,
                \DevSarto\TelescopeLens\Commands\AlertsEvaluateCommand::class,
                \DevSarto\TelescopeLens\Commands\ReconcileTicketsCommand::class,
                \DevSarto\TelescopeLens\Commands\SpoolFlushCommand::class,
                \DevSarto\TelescopeLens\Commands\HeartbeatCommand::class,
                \DevSarto\TelescopeLens\Commands\MonitorCheckCommand::class,
            ]);
        }

        if (class_exists(\Illuminate\Foundation\Console\AboutCommand::class)) {
            \Illuminate\Foundation\Console\AboutCommand::add('Telescope Lens', fn () => [
                'Version'       => TelescopeLens::VERSION,
                'Vector Store'  => config('telescope-lens.vector_store.driver', 'qdrant'),
                'LLM Provider'  => config('telescope-lens.llm.driver', 'ollama'),
                'Embedder'      => config('telescope-lens.embedding.provider', 'auto'),
                'Path'          => '/' . config('telescope-lens.route.prefix', 'telescope-lens'),
                'Issues'        => config('telescope-lens.issues.enabled', true) ? 'enabled' : 'disabled',
                'Alert Channels' => implode(', ', app(AlertDispatcher::class)->channels()) ?: 'none',
            ]);
        }

        $this->registerRoutes();
    }

    /**
     * Adds `telescope_entries.search_text` when the table exists without it.
     * Safe to call at any time; does nothing when there is nothing to do.
     */
    public static function ensureSearchTextColumn(): bool
    {
        try {
            $connection = config('telescope.storage.database.connection') ?: config('database.default');
            $schema     = \Illuminate\Support\Facades\Schema::connection($connection);

            if (! $schema->hasTable('telescope_entries') || $schema->hasColumn('telescope_entries', 'search_text')) {
                return false;
            }

            $schema->table('telescope_entries', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->text('search_text')->nullable();
            });

            return true;
        } catch (\Throwable $e) {
            LensLog::warning('could not add telescope_entries.search_text — ' . $e->getMessage()
            );

            return false;
        }
    }

    protected function registerTelescopeListener(): void
    {
        if (!class_exists(\Laravel\Telescope\Telescope::class)) {
            return;
        }

        // Normalize IncomingEntry objects to the snake_case shape TelescopeListener::handle() expects.
        $hook = function (array $incomingEntries) {
            try {
                $entries = array_map(function ($e) {
                    return (object) [
                        'uuid'                    => $e->uuid,
                        'type'                    => $e->type,
                        // Telescope's database driver has already replaced the content of every
                        // non-exception entry with its JSON string by the time hooks run; encoding
                        // that again would hide the request / job context from everything below.
                        'content'                 => is_string($e->content)
                            ? $e->content
                            : json_encode($e->content, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                        'batch_id'                => $e->batchId ?? null,
                        // familyHash() — exception entries compute it in the method; the property stays null.
                        'family_hash'             => method_exists($e, 'familyHash') ? $e->familyHash() : ($e->familyHash ?? null),
                        'created_at'              => $e->recordedAt ?? now()->toDateTimeString(),
                        'should_display_on_index' => 1,
                    ];
                }, $incomingEntries);

                // The live exception behind each exception entry, when Telescope still carries it:
                // it knows the function of every frame and what caused it.
                $exceptions = [];
                foreach ($incomingEntries as $e) {
                    if (($e->exception ?? null) instanceof \Throwable) {
                        $exceptions[(string) $e->uuid] = $e->exception;
                    }
                }

                // Issues first: independent of the AI indexing below.
                $this->app->make(Capturer::class)->captureBatch($entries, $exceptions);

                /** @var TelescopeListener $listener */
                $listener = $this->app->make(TelescopeListener::class);
                $listener->handle($entries);
            } catch (\Throwable $e) {
                try {
                    LensLog::warning('afterStoring hook failed', [
                        'exception' => $e::class,
                    ]);
                } catch (\Throwable) {
                    // A broken logger must not interrupt the remaining Telescope hooks.
                }
            }

            // Telescope runs its hooks with `every`, so a falsy return would stop
            // the hooks that come after ours.
            return true;
        };

        // Telescope calls its afterStoring hooks with Collection::every(), which stops at
        // the first hook that returns a falsy value — and Telescope's own ModelWatcher
        // registers one that returns nothing. Appended after it, this hook would never
        // run in an application that has ModelWatcher enabled (the default). So it goes
        // first, and returns true so the rest of the chain still runs.
        if (property_exists(\Laravel\Telescope\Telescope::class, 'afterStoringHooks')
            && is_array(\Laravel\Telescope\Telescope::$afterStoringHooks)) {
            array_unshift(\Laravel\Telescope\Telescope::$afterStoringHooks, $hook);
        } else {
            \Laravel\Telescope\Telescope::afterStoring($hook);
        }
    }

    /** Housekeeping the package needs, added to the application's own scheduler. */
    protected function registerSchedule(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, function ($schedule) {
            $mode = TelescopeLens::mode();

            if ($mode !== 'agent' && config('telescope-lens.issues.enabled', true) && config('telescope-lens.issues.retention.schedule', true)) {
                $schedule->command('telescope-lens:issues:prune')->dailyAt('03:17')->withoutOverlapping();
            }

            if ($mode !== 'agent' && config('telescope-lens.issues.enabled', true) && config('telescope-lens.alerts.evaluate_schedule', true)) {
                $schedule->command('telescope-lens:alerts:evaluate')->everyFiveMinutes()->withoutOverlapping();
            }

            $digest = (string) config('telescope-lens.alerts.digest.schedule', '');
            if ($mode !== 'agent' && in_array($digest, ['daily', 'weekly'], true)) {
                $at    = (string) config('telescope-lens.alerts.digest.at', '09:00');
                $event = $schedule->command('telescope-lens:alerts:digest', ['--period' => $digest]);
                $digest === 'weekly' ? $event->weeklyOn(1, $at) : $event->dailyAt($at);
            }

            if (config('telescope-lens.spool.enabled', true) && config('telescope-lens.spool.schedule', true)) {
                $schedule->command('telescope-lens:spool:flush')->everyMinute()->withoutOverlapping();
            }

            if (($mode === 'agent' || DeferredTransport::forwarding()) && config('telescope-lens.agent.heartbeat', true)) {
                $schedule->command('telescope-lens:heartbeat')->everyMinute();
            }

            if ($mode === 'monitor' && config('telescope-lens.monitor.schedule', true)) {
                $schedule->command('telescope-lens:monitor:check')->everyMinute()->withoutOverlapping();
            }
        });
    }

    protected function registerGate(): void
    {
        $gateName = config('telescope-lens.authorization.gate', 'viewTelescopeLens');

        if (!$gateName) {
            return;
        }

        Gate::define($gateName, function ($user) {
            $allowed = config('telescope-lens.authorization.allowed_emails', []);

            if (!empty($allowed)) {
                return in_array($user->email, $allowed);
            }

            if (Gate::has('viewTelescope')) {
                return Gate::check('viewTelescope');
            }

            return !app()->environment('production');
        });
    }

    protected function registerRoutes(): void
    {
        // Errors from browsers. Public by design: the key and the list of allowed origins decide.
        // Outside the dashboard prefix, so the address does not change with it. Answers 401 on
        // an agent, which has no keys of its own.
        Route::middleware([
            \DevSarto\TelescopeLens\Http\Middleware\IgnoreTelescopeRecording::class,
            \DevSarto\TelescopeLens\Http\Middleware\AuthorizeBrowserKey::class,
        ])->group(function () {
            Route::match(['POST', 'OPTIONS'], \DevSarto\TelescopeLens\Services\Browser\BrowserSdk::PATH, [\DevSarto\TelescopeLens\Http\Controllers\BrowserIngestController::class, 'errors']);
        });

        // Where agents report. Not part of the dashboard: no session, no CSRF, and open in
        // production — the bearer token of the sending application is the way in.
        if (TelescopeLens::mode() === 'monitor') {
            Route::group([
                'prefix'     => config('telescope-lens.route.prefix', 'telescope-lens'),
                'middleware' => [\DevSarto\TelescopeLens\Http\Middleware\IgnoreTelescopeRecording::class],
            ], function () {
                Route::post('/ingest', [\DevSarto\TelescopeLens\Http\Controllers\IngestController::class, 'events']);
                Route::post('/heartbeat', [\DevSarto\TelescopeLens\Http\Controllers\IngestController::class, 'heartbeat']);
            });
        }

        if (!config('telescope-lens.route.enabled', true)) {
            return;
        }

        $isProduction      = $this->app->environment('production');
        $productionEnabled = config('telescope-lens.route.production_enabled', false);

        if ($isProduction && !$productionEnabled) {
            return;
        }

        Route::group([
            'prefix'     => config('telescope-lens.route.prefix', 'telescope-lens'),
            'middleware' => array_merge(
                config('telescope-lens.route.middleware', ['web']),
                [
                    \DevSarto\TelescopeLens\Http\Middleware\IgnoreTelescopeRecording::class,
                    \DevSarto\TelescopeLens\Http\Middleware\AuthorizeTelescopeLens::class,
                ]
            ),
        ], function () {
            $this->loadRoutesFrom(__DIR__ . '/../routes/telescope-lens.php');
        });
    }
}
