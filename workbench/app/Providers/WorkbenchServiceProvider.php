<?php

namespace Workbench\App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Telescope\Watchers\QueryWatcher;

/**
 * Demo app only. Testbench's base_path() is a skeleton app inside vendor/, so Telescope's
 * "skip vendor frames" rule looks in the wrong vendor folder and credits every query to the
 * framework's event dispatcher. Pointing it at this project's vendor/ gives queries the
 * route line that ran them, as in a normal application.
 */
final class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config(['telescope.watchers.' . QueryWatcher::class . '.ignore_paths' => [dirname(__DIR__, 3) . '/vendor']]);
    }
}
