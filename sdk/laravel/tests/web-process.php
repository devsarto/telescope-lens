<?php

// A process as a web server has it, for WebProcessTest: web-process.php inbox requests exit|return

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Lens\Laravel\LensServiceProvider;

require __DIR__ . '/../../../vendor/autoload.php';
[, $inbox, $requests, $end] = $argv;
$_ENV = ['APP_RUNNING_IN_CONSOLE' => 'false', 'LENS_ENABLED' => 'true', 'LENS_INBOX' => $inbox, 'DB_CONNECTION' => 'testing'] + $_ENV;

final class SettingsFromTheDatabase extends ServiceProvider
{
    public function boot(): void
    {
        DB::select('select 1 as setting');
        Route::get('/page/{end}', static function (string $end): string {
            DB::select('select 2 as page');

            return $end === 'exit' ? exit : 'ok';
        });
    }
}

$app = Orchestra\Testbench\Foundation\Application::create(options: [
    'extra' => ['providers' => [LensServiceProvider::class, SettingsFromTheDatabase::class]],
]);

for ($i = 0; $i < $requests; $i++) {
    $kernel   = $app->make(Kernel::class);
    $request  = Request::create("/page/{$end}");
    $kernel->terminate($request, $kernel->handle($request));
    echo is_file("{$inbox}/inbox.ndjson") ? "written\n" : "not yet\n";
}
