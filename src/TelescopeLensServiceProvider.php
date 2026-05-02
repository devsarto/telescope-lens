<?php

namespace DevSarto\TelescopeLens;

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

        // Bind VectorStore based on configured driver (qdrant or pgvector)
        $this->app->singleton(VectorStore::class, function ($app) {
            $driver = config('telescope-lens.vector_store.driver', 'qdrant');

            if ($driver === 'pgvector') {
                return new PgvectorService(
                    config('telescope-lens.pgvector.connection')
                );
            }

            // Default: Qdrant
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
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'telescope-lens');
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        $this->registerGate();
        $this->registerTelescopeListener();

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
            ]);
        }

        if (class_exists(\Illuminate\Foundation\Console\AboutCommand::class)) {
            \Illuminate\Foundation\Console\AboutCommand::add('Telescope Sarto', fn () => [
                'Version'       => '1.x',
                'Vector Store'  => config('telescope-lens.vector_store.driver', 'qdrant'),
                'LLM Provider'  => config('telescope-lens.llm.driver', 'ollama'),
                'Embedder'      => config('telescope-lens.embedding.provider', 'auto'),
                'Path'          => config('telescope-lens.path', 'telescope-lens'),
            ]);
        }

        $this->registerRoutes();
    }

    protected function registerTelescopeListener(): void
    {
        // Auto-wire TelescopeListener via Telescope::afterStoring() so new entries dispatch
        // IndexBatchJob for real-time vector indexing (queued, non-blocking).
        if (!class_exists(\Laravel\Telescope\Telescope::class)) {
            return;
        }

        // afterStoring passes IncomingEntry[] objects; we normalise them to the
        // shape that TelescopeListener::handle() expects (snake_case, same as EntryModel).
        \Laravel\Telescope\Telescope::afterStoring(function (array $incomingEntries) {
            try {
                $entries = array_map(function ($e) {
                    return (object) [
                        'uuid'                    => $e->uuid,
                        'type'                    => $e->type,
                        'content'                 => json_encode($e->content),
                        'batch_id'                => $e->batchId ?? null,
                        'family_hash'             => $e->familyHash ?? null,
                        'created_at'              => $e->recordedAt ?? now()->toDateTimeString(),
                        'should_display_on_index' => 1,
                    ];
                }, $incomingEntries);

                /** @var TelescopeListener $listener */
                $listener = $this->app->make(TelescopeListener::class);
                $listener->handle($entries);
            } catch (\Throwable $e) {
                // Never let job dispatch failures break the request lifecycle
                \Illuminate\Support\Facades\Log::warning(
                    'telescope-lens: afterStoring hook failed — ' . $e->getMessage()
                );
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

            // Fall back to Telescope's own gate if it is defined
            if (Gate::has('viewTelescope')) {
                return Gate::check('viewTelescope');
            }

            // Default: deny in production, allow in all other environments
            return !app()->environment('production');
        });
    }

    protected function registerRoutes(): void
    {
        if (!config('telescope-lens.route.enabled', true)) {
            return;
        }

        // Skip registration in production unless the developer explicitly opts in
        $isProduction = $this->app->environment('production');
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
