<?php

namespace DevSarto\TelescopeSarto;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use DevSarto\TelescopeSarto\Commands\InstallCommand;
use DevSarto\TelescopeSarto\Commands\McpServerCommand;
use DevSarto\TelescopeSarto\Commands\PruneCommand;
use DevSarto\TelescopeSarto\Commands\StatusCommand;
use DevSarto\TelescopeSarto\Commands\ConfigureCommand;
use DevSarto\TelescopeSarto\Commands\SyncEntriesCommand;
use DevSarto\TelescopeSarto\Contracts\VectorStore;
use DevSarto\TelescopeSarto\Listeners\TelescopeListener;
use DevSarto\TelescopeSarto\Services\BatchExpander;
use DevSarto\TelescopeSarto\Services\Embedder;
use DevSarto\TelescopeSarto\Services\LLMAdapter;
use DevSarto\TelescopeSarto\Services\PgvectorService;
use DevSarto\TelescopeSarto\Services\QdrantService;
use DevSarto\TelescopeSarto\Services\QueryProcessorService;

class TelescopeSartoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/telescope-sarto.php', 'telescope-sarto'
        );

        // Bind VectorStore based on configured driver (qdrant or pgvector)
        $this->app->singleton(VectorStore::class, function ($app) {
            $driver = config('telescope-sarto.vector_store.driver', 'qdrant');

            if ($driver === 'pgvector') {
                return new PgvectorService(
                    config('telescope-sarto.pgvector.connection')
                );
            }

            // Default: Qdrant
            $url    = parse_url(config('telescope-sarto.qdrant.url', 'http://localhost:6333'));
            $host   = $url['host'] ?? 'localhost';
            $port   = $url['port'] ?? 6333;
            $apiKey = config('telescope-sarto.qdrant.api_key');
            return new QdrantService($host, $port, $apiKey ?: null);
        });

        // Keep concrete aliases for code that type-hints QdrantService directly
        $this->app->singleton(QdrantService::class, function ($app) {
            $url    = parse_url(config('telescope-sarto.qdrant.url', 'http://localhost:6333'));
            $host   = $url['host'] ?? 'localhost';
            $port   = $url['port'] ?? 6333;
            $apiKey = config('telescope-sarto.qdrant.api_key');
            return new QdrantService($host, $port, $apiKey ?: null);
        });

        $this->app->singleton(Embedder::class, fn () => new Embedder(
            config('telescope-sarto.embedding.provider', 'auto')
        ));

        $this->app->singleton(LLMAdapter::class, fn () => new LLMAdapter(
            config('telescope-sarto.llm.driver', 'openai')
        ));

        $this->app->singleton(QueryProcessorService::class, fn ($app) =>
            new QueryProcessorService($app->make(LLMAdapter::class))
        );

        $this->app->singleton(BatchExpander::class, fn () => new BatchExpander());
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'telescope-sarto');

        $this->registerGate();
        $this->registerTelescopeListener();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/telescope-sarto.php' => config_path('telescope-sarto.php'),
            ], 'telescope-sarto-config');

            $this->publishes([
                __DIR__ . '/../database/migrations' => database_path('migrations'),
            ], 'telescope-sarto-migrations');

            $this->publishes([
                __DIR__ . '/../resources/views/telescope/layout.blade.php' => resource_path('views/vendor/telescope/layout.blade.php'),
            ], 'telescope-sarto-telescope-views');

            $this->commands([
                InstallCommand::class,
                McpServerCommand::class,
                SyncEntriesCommand::class,
                PruneCommand::class,
                StatusCommand::class,
                ConfigureCommand::class,
            ]);
        }

        $this->registerRoutes();
    }

    protected function registerTelescopeListener(): void
    {
        // Auto-wire TelescopeListener via Telescope::afterStoring() so new entries are
        // embedded and synced to Qdrant in real time without manual wiring by the user.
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
                        // tags come from TelescopeListener via telescope_entries_tags — not in IncomingEntry payload
                    ];
                }, $incomingEntries);

                /** @var TelescopeListener $listener */
                $listener = $this->app->make(TelescopeListener::class);
                $listener->handle($entries);
            } catch (\Throwable $e) {
                // Never let embedding failures break the request lifecycle
                if (function_exists('logger')) {
                    logger()->warning('TelescopeSarto: real-time sync failed — ' . $e->getMessage());
                }
            }
        });
    }

    protected function registerGate(): void
    {
        $gateName = config('telescope-sarto.authorization.gate', 'viewTelescopeSarto');

        if (!$gateName) {
            return;
        }

        Gate::define($gateName, function ($user) {
            $allowed = config('telescope-sarto.authorization.allowed_emails', []);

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
        if (!config('telescope-sarto.route.enabled', true)) {
            return;
        }

        // Skip registration in production unless the developer explicitly opts in
        $isProduction = $this->app->environment('production');
        $productionEnabled = config('telescope-sarto.route.production_enabled', false);

        if ($isProduction && !$productionEnabled) {
            return;
        }

        Route::group([
            'prefix'     => config('telescope-sarto.route.prefix', 'telescope-sarto'),
            'middleware' => array_merge(
                config('telescope-sarto.route.middleware', ['web']),
                [
                    \DevSarto\TelescopeSarto\Http\Middleware\IgnoreTelescopeRecording::class,
                    \DevSarto\TelescopeSarto\Http\Middleware\AuthorizeTelescopeSarto::class,
                ]
            ),
        ], function () {
            $this->loadRoutesFrom(__DIR__ . '/../routes/telescope-sarto.php');
        });
    }
}
