<?php

use Illuminate\Support\Facades\Artisan;

/*
| Demo app only: fills every screen of the dashboard with two weeks of believable data.
|   php vendor/bin/testbench lens:demo-seed --fresh
*/
Artisan::command('lens:demo-seed {--fresh : Delete the issues, timings and task history first}', function () {
    require_once __DIR__ . '/../app/DemoSeeder.php';

    $started = microtime(true);
    foreach (app(\Workbench\App\DemoSeeder::class)->run((bool) $this->option('fresh')) as $line) {
        $this->line("  ✓ {$line}");
    }
    $this->info(sprintf('Seeded in %.1fs. Open http://127.0.0.1:8000/telescope-lens', microtime(true) - $started));
})->purpose('Fill the demo app with realistic issues, timings and scheduled tasks');
