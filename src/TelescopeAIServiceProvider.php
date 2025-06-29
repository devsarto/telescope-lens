<?php

namespace ShehabEltawel\TelescopeAI;

use Illuminate\Support\ServiceProvider;
use ShehabEltawel\TelescopeAI\Commands\InstallCommand;
use ShehabEltawel\TelescopeAI\Commands\SyncEntriesCommand;
use ShehabEltawel\TelescopeAI\Commands\PruneCommand;

class TelescopeAIServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/telescope-ai.php', 'telescope-ai'
        );
    }

    public function boot()
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/telescope-ai.php' => config_path('telescope-ai.php'),
            ], 'telescope-ai-config');

            $this->commands([
                InstallCommand::class,
                SyncEntriesCommand::class,
                PruneCommand::class,
            ]);
        }
    }
}
